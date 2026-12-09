<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/utils.funcs.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/SiteConfig.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/Account.class.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/db/UsersImages.class.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/db/UsersImagesFolders.class.php';
require_once $_SERVER['DOCUMENT_ROOT'] . "/libs/CloudflareUploadWebhook.class.php";
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/S3Service.class.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/Upload/MediaUrlGenerator.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/LegacyBlacklist.class.php';
require $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';

use Aws\S3\S3Client;
use Aws\Exception\AwsException;

/**
 * A refusal or fault with a caller-facing reason attached.
 *
 * Every gate in this class used to `throw new Exception('...')` and be caught
 * into `return false`, which the route turned into a blanket 500. A banned
 * account, a legal hold, an expired plan and a hard R2 rejection were therefore
 * indistinguishable to the client: all showed "HTTP 500", none could be
 * translated, and the retry logic re-sent a permanently doomed request seven
 * times. Carrying the code and the HTTP status on the exception lets the route
 * answer accurately without re-deriving the reason from prose.
 *
 * `$errorCode` (not `$code`) because Exception::getCode() is an int and taken.
 */
class UploadRefusal extends Exception
{
  public string $errorCode;
  public int $httpStatus;

  public function __construct(string $errorCode, int $httpStatus, string $message)
  {
    parent::__construct($message);
    $this->errorCode = $errorCode;
    $this->httpStatus = $httpStatus;
  }
}

/**
 * S3Multipart class for handling AWS S3 multipart uploads
 * 
 * This class handles the presigning of S3 multipart upload operations:
 * - Creating multipart uploads
 * - Signing individual parts
 * - Completing multipart uploads
 * - Aborting multipart uploads
 * 
 * Usage:
 * $s3Multipart = new S3Multipart($awsConfig, $db);
 * try {
 *   $result = $s3Multipart->createMultipartUpload($filename, $contentType, $metadata, $userNpub, $userUuid);
 * } catch (UploadRefusal $e) {
 *   // $e->errorCode / $e->httpStatus carry the caller-facing reason.
 * }
 */
class S3Multipart
{
  private $s3Client;
  private $bucket;
  private $db;
  private $usersImages;
  private $usersImagesFolders;
  private $s3Service;
  private $userNpub;
  private $uploadWebhook;
  private $awsConfig;

  /**
   * Constructor
   * 
   * @param array $awsConfig AWS configuration array
   * @param mysqli $db Database connection
   */
  public function __construct($awsConfig, $db)
  {
    // Initialize S3 client for the upload bucket (separate from main storage)
    if (
      !isset($awsConfig['upload']['credentials']['key']) ||
      !isset($awsConfig['upload']['credentials']['secret']) ||
      !isset($awsConfig['upload']['region']) ||
      !isset($awsConfig['upload']['bucket'])
    ) {
      throw new Exception("S3 upload credentials are not set in the config file.");
    }

    $this->awsConfig = $awsConfig;
    $this->s3Client = new S3Client($awsConfig['upload']);
    $this->bucket = $awsConfig['upload']['bucket'];
    $this->db = $db;
    $this->usersImages = new UsersImages($db);
    $this->usersImagesFolders = new UsersImagesFolders($db);
    $this->s3Service = new S3Service($awsConfig);
    $this->userNpub = $_SESSION['usernpub'] ?? '';
    // Upload hook class
    $this->uploadWebhook = new CloudflareUploadWebhook(
      $_SERVER['NB_API_UPLOAD_SECRET'],
      $_SERVER['NB_API_UPLOAD_INFO_URL'],
    );
  }

  /**
   * Create a multipart upload
   * 
   * @param string $filename Original filename
   * @param string $contentType MIME type
   * @param array $metadata Additional metadata
   * @param string $userNpub User's npub
   * @return array Upload ID and key
   * @throws UploadRefusal on every failure path — policy refusals (banned,
   *         locked, expired, not found) and classified storage faults alike.
   *         This method never returns false.
   */
  public function createMultipartUpload(string $filename, string $contentType, array $metadata, string $userNpub, string $userUuid = '')
  {
    try {
      // The stable uuid is the identity that keys the upload (an npub-less email
      // account has no npub). npub stays optional and only drives the npub-keyed
      // ban check below.
      if ($userUuid === '') {
        throw new UploadRefusal('bad-request', 400, 'userUuid is required');
      }

      // Hard-fail banned npubs before we hand out any presigned URLs.
      // Until this gate landed, the entire /s3/multipart path bypassed
      // every blacklist check (UploadValidator only runs inside
      // MultimediaUpload — S3Multipart is its own pipeline). A banned npub
      // could keep uploading large files via the dashboard's multipart flow
      // even after their npub was blacklisted on every other route.
      // The check uses the legacy `blacklist` table which both abuse and
      // CSAM bans write to. It is npub-keyed, so it only applies to accounts
      // that have an npub; an email-only account is gated by isLocked/isExpired.
      if ($userNpub !== '' && (new LegacyBlacklist($this->db))->isNpubBanned($userNpub)) {
        error_log('S3Multipart: blocked banned npub ' . $userNpub);
        throw new UploadRefusal('account-banned', 403, 'npub is blacklisted');
      }

      // Validate user account — resolve from npub when present, else the uuid.
      $account = $userNpub !== '' ? new Account($userNpub, $this->db) : Account::fromUuid($userUuid, $this->db);
      if ($account === null || !$account->accountExists()) {
        throw new UploadRefusal('not-found', 404, 'account not found');
      }
      // Ban gate, email-aware: isBanned() checks the npub blacklist AND the email
      // blacklist, so a banned key-less account is blocked here too (the npub-only
      // fast check above can't reach it).
      if ($account->isBanned()) {
        error_log('S3Multipart: blocked banned account ' . $userUuid);
        throw new UploadRefusal('account-banned', 403, 'account is banned');
      }
      // Legal-hold lockout (CSAM evidence preservation) AND expiry both block
      // large uploads. isLocked covers the uuid-keyed termination path that an
      // npub-less account would otherwise miss (the npub blacklist can't reach it).
      if ($account->isLocked()) {
        throw new UploadRefusal('account-locked', 423, 'account is under legal hold');
      }
      if ($account->isExpired()) {
        throw new UploadRefusal('account-expired', 403, 'subscription has expired');
      }

      // Generate unique key for the upload — uuid-prefixed so an npub-less
      // account is addressable. The Worker's ownsKey accepts both prefixes.
      $key = $this->generateUploadKey($filename, $userUuid, $contentType);

      // Create multipart upload. Every metadata value goes through
      // encodeMetaValue — these become SIGNED x-amz-meta-* headers, and R2
      // rejects the whole request with SignatureDoesNotMatch if any of them
      // does not survive header canonicalization unchanged.
      $result = $this->s3Client->createMultipartUpload([
        'Bucket' => $this->bucket,
        'Key' => $key,
        'ContentType' => $contentType,
        'Metadata' => array_map([self::class, 'encodeMetaValue'], [
          'original-filename' => $filename,
          'user-npub' => $userNpub,
          'user-uuid' => $userUuid,
          'upload-time' => (string)time(),
          'metadata' => (string)json_encode($metadata)
        ])
      ]);

      $uploadId = $result['UploadId'];

      $uploadIdShort = substr($uploadId, 0, 10);
      $userNpubShort = substr($userNpub, 0, 10);
      $keyShort = substr($key, 0, 10);
      error_log("Created multipart upload: $uploadIdShort for user: $userNpubShort, key: $keyShort");

      return [
        'uploadId' => $uploadId,
        'key' => $key
      ];
    } catch (UploadRefusal $e) {
      // Already carries its reason — let the route answer with it verbatim.
      throw $e;
    } catch (AwsException $e) {
      error_log(
        'AWS Error creating multipart upload: ' . $e->getAwsErrorCode() .
        ' (http ' . (string)$e->getStatusCode() . '): ' . $e->getMessage()
      );
      throw self::refusalFromAws($e, 'create');
    } catch (Exception $e) {
      // Detail to the log only. The refusal message travels to the client, and
      // an unexpected throw can carry internal paths or object keys.
      error_log('Error creating multipart upload: ' . $e->getMessage());
      throw new UploadRefusal('internal', 500, 'failed to create multipart upload');
    }
  }

  /**
   * Classify an object-storage failure as permanent or retryable.
   *
   * The distinction is the whole point: a 4xx from R2 (SignatureDoesNotMatch,
   * InvalidArgument, EntityTooLarge) is DETERMINISTIC — the identical request
   * will fail identically, so retrying only burns the user's bandwidth and
   * delays the error. That is exactly what happened when every storage failure
   * looked like a 500 and the client's "5xx means transient" rule retried a
   * doomed CreateMultipartUpload seven times. A 5xx or a connection error is
   * genuinely worth another attempt.
   *
   * @param AwsException $e The SDK exception
   * @param string $op Operation name, for the log line
   * @return UploadRefusal
   */
  private static function refusalFromAws(AwsException $e, string $op): UploadRefusal
  {
    $status = (int)$e->getStatusCode();
    $awsCode = (string)$e->getAwsErrorCode();
    // getStatusCode() is 0 when the request never got a response (DNS, TLS,
    // connection reset) — no server verdict, so treat it as retryable.
    if ($status >= 400 && $status < 500) {
      return new UploadRefusal('upstream-rejected', 502, "storage rejected $op: $awsCode");
    }
    return new UploadRefusal('upstream-unavailable', 503, "storage unavailable on $op: $awsCode");
  }

  /**
   * Complete multipart upload
   * 
   * @param string $uploadId Upload ID
   * @param string $key Object key
   * @param array $parts Array of parts with PartNumber and ETag
   * @param string $userNpub User's npub
   * @return array Success data
   * @throws UploadRefusal on every failure path, carrying the caller-facing
   *         code + HTTP status. Permanent refusals (ownership, ban) and
   *         retryable step faults (metadata read, copy, DB insert) are
   *         distinguished so the client only retries what can succeed.
   *         This method never returns false or an ['error' => ...] array.
   */
  public function completeMultipartUpload(string $uploadId, string $key, array $parts, string $userNpub, string $userUuid = '')
  {
    try {
      if ($userUuid === '') {
        throw new UploadRefusal('bad-request', 400, 'userUuid is required');
      }
      // Validate user owns this upload — staging keys are strictly uuid-prefixed.
      // Code is `not-found` (never confirm a foreign key exists); status stays
      // 403, matching the Worker route's ownsKey refusal.
      if (!$this->validateUserOwnership($key, $userUuid)) {
        throw new UploadRefusal('not-found', 403, 'caller does not own this upload');
      }

      // Idempotency guard. A retried completion — disconnect recovery, a lost
      // 200, or a client re-drive after the route now returns an error on
      // failure — must be a NO-OP, never a second copy to final storage and a
      // second users_images row (duplicate file, double-counted storage).
      // checkForCompletedUpload is uuid-keyed (its param is named $userNpub but
      // findByFilenameAndUser resolves owner→uuid, and /status passes the uuid).
      // It only reports 'fully_completed' when a DB row already exists for this
      // exact key's filename — a random nanoid, unique per create — so this can
      // never false-positive across different uploads, and it does NOT trigger
      // on the first completion (then only the staging object exists).
      $alreadyRecorded = $this->checkForCompletedUpload($key, $userUuid);
      if ($alreadyRecorded !== null && ($alreadyRecorded['status'] ?? '') === 'fully_completed') {
        error_log('S3Multipart: complete is a no-op, file already recorded: ' . substr(basename($key), 0, 16));
        return [
          'location' => null,
          'bucket' => $this->bucket,
          'key' => $key,
          'etag' => null,
          'fileData' => $alreadyRecorded,
        ];
      }

      // Re-check the ban list at completion. Catches the case where a user
      // created the multipart upload before being banned and is now trying to
      // publish the assembled file. npub → cheap indexed check; key-less account
      // → resolve from uuid and ask isBanned() (which also covers the email
      // list). Best-effort cleanup of the S3 parts on abort below — even if
      // cleanup fails, the file never becomes publicly accessible because we
      // don't run the copy step or insert the DB row.
      $bannedAtComplete = false;
      if ($userNpub !== '') {
        $bannedAtComplete = (new LegacyBlacklist($this->db))->isNpubBanned($userNpub);
      } else {
        $acct = Account::fromUuid($userUuid, $this->db);
        $bannedAtComplete = $acct !== null && $acct->isBanned();
      }
      if ($bannedAtComplete) {
        error_log('S3Multipart: blocked banned account at complete; aborting upload ' . substr($uploadId, 0, 10));
        try {
          $this->s3Client->abortMultipartUpload([
            'Bucket' => $this->bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
          ]);
        } catch (\Throwable $abortError) {
          error_log('S3Multipart: abort after ban-check failure: ' . $abortError->getMessage());
        }
        throw new UploadRefusal('account-banned', 403, 'account is banned at completion');
      }

      // Check if object already exists as a completed upload (disconnect scenario)
      $s3ObjectExists = $this->checkS3ObjectExists($key);
      
      if ($s3ObjectExists) {
        // Object already exists - skip S3 completion, just do copy and DB work
        $uploadIdShort = substr($uploadId, 0, 10);
        error_log("S3 object already exists for upload: $uploadIdShort - skipping S3 completion, doing copy+DB only");
        
        // Get upload metadata from existing S3 object
        $uploadInfo = $this->getUploadInfoFromS3($uploadId, $key);
        
        if (!$uploadInfo) {
          // A metadata read blip — retryable, nothing has been copied yet.
          error_log("Failed to get upload info from existing S3 object for upload: " . substr($uploadId, 0, 10));
          throw new UploadRefusal('upstream-unavailable', 503, 'failed to read upload info from storage');
        }
        
      } else {
        // Normal flow - complete the multipart upload first
        
        // Format parts for AWS
        $awsParts = [];
        foreach ($parts as $part) {
          $awsParts[] = [
            'ETag' => $part['ETag'],
            'PartNumber' => (int)$part['PartNumber']
          ];
        }

        // Sort parts by part number
        usort($awsParts, function ($a, $b) {
          return $a['PartNumber'] - $b['PartNumber'];
        });

        // Complete the multipart upload
        $result = $this->s3Client->completeMultipartUpload([
          'Bucket' => $this->bucket,
          'Key' => $key,
          'UploadId' => $uploadId,
          'MultipartUpload' => [
            'Parts' => $awsParts
          ]
        ]);

        // Get upload metadata from S3 after completion
        $uploadInfo = $this->getUploadInfoFromS3($uploadId, $key);
      }

      if (!$uploadInfo) {
        error_log("Failed to get upload info from S3 for upload: " . substr($uploadId, 0, 10));
        throw new UploadRefusal('upstream-unavailable', 503, 'failed to read upload info from storage');
      }

      // An image takes the same pipeline as a small upload: private metadata
      // stripped (or the upload refused), orientation fixed, HEIC/TIFF
      // converted, dimensions, blurhash, the image CDN and the image webhook.
      // The copy below would publish the original bytes untouched, as a plain
      // download. Sniffed from the bytes as well as the declared type: the
      // type is the client's word, and no image may skip the stripping by its
      // label.
      if ($this->isImageUpload($key, (string)($uploadInfo['contentType'] ?? ''))) {
        return $this->completeImageUpload($key, $uploadInfo, $userNpub, $userUuid, $result ?? null);
      }

      // Copy file to final storage bucket using existing S3Service
      $copyResult = $this->copyToFinalStorage($key, $uploadInfo);

      if (!$copyResult) {
        // copyToFinalStorage collapses its AwsExceptions internally, so the
        // 4xx/5xx split is not visible here; a copy fault is overwhelmingly a
        // transient R2/network blip and completion is idempotent — retryable.
        error_log("Failed to copy file to final storage for upload: " . substr($uploadId, 0, 10));
        throw new UploadRefusal('upstream-unavailable', 503, 'failed to copy to final storage');
      }

      // Store in database now that upload is complete
      $fileId = $this->storeInDatabase($uploadInfo, $copyResult);

      if (!$fileId) {
        // storeInDatabase returns false on a GENUINE insert failure (no row
        // written) OR when a CONCURRENT completion already stored this file —
        // `image` is UNIQUE, so our INSERT degraded to an ON DUPLICATE KEY
        // UPDATE and insert_id came back 0. Distinguish the two before touching
        // storage: only an object that NOTHING records may be deleted, else we
        // would delete a file a winning completion legitimately owns (orphaned
        // row + lost file). Read against the primary, so this is authoritative.
        $existing = $this->usersImages->findByFilenameAndUser(basename($copyResult['destinationKey']), $userUuid);
        if ($existing) {
          error_log('S3Multipart: complete lost an insert race but the file is recorded; returning it: ' . substr(basename($copyResult['destinationKey']), 0, 16));
          return [
            'location' => null,
            'bucket' => $this->bucket,
            'key' => $key,
            'etag' => $copyResult['etag'] ?? null,
            'fileData' => $this->getFileDataById((int)$existing['id'], $uploadInfo, $copyResult),
          ];
        }

        // Genuine failure: no DB row points at the just-copied object. Delete it
        // (+ its backup / -pro-av replicas) so we never leave a file that no row
        // references — the exact "worst case": billed storage, invisible to the
        // user, uncounted against quota. deleteFromS3 is idempotent (NoSuchKey
        // == success). A client retry is then clean: no row exists, the
        // idempotency guard above won't short-circuit, so a fresh re-copy +
        // insert can succeed.
        error_log("Failed to store file in database for upload: " . substr($uploadId, 0, 10) . " — deleting orphaned final object");
        try {
          $this->s3Service->deleteFromS3($copyResult['destinationKey'], true, $copyResult['mimeType']);
        } catch (\Throwable $cleanupError) {
          error_log('S3Multipart: failed to clean up orphaned final object after DB failure: ' . $cleanupError->getMessage());
        }
        // Retryable by design: the orphaned object was just deleted, so a
        // client re-drive gets a clean re-copy + insert (see comment above).
        throw new UploadRefusal('upstream-unavailable', 503, 'failed to record file in database');
      }

      // Auto-extract video poster (best-effort, never fails the upload)
      if (str_starts_with($copyResult['mimeType'], 'video/')) {
        try {
          require_once __DIR__ . '/VideoPosterExtractor.class.php';

          // Generate presigned URL from R2 final storage for ffmpeg to read
          $posterBucket = $this->awsConfig['r2']['bucket']
            . SiteConfig::getBucketSuffix('professional_account_video');
          $presignedUrl = getPresignedUrlFromObjectKey(
            $copyResult['filename'],
            $this->awsConfig['r2']['endpoint'],
            $this->awsConfig['r2']['credentials']['key'],
            $this->awsConfig['r2']['credentials']['secret'],
            $posterBucket,
            300
          );

          if (!empty($presignedUrl)) {
            $posterExtractor = new VideoPosterExtractor($this->awsConfig, $this->usersImages);
            $posterExtractor->extractAndUpload(
              $presignedUrl,
              $copyResult['filename'],
              $fileId,
              $uploadInfo['userNpub']
            );
          }
        } catch (\Throwable $e) {
          error_log("Auto poster extraction (multipart) failed: " . $e->getMessage());
        }
      }

      // Get the complete file data for frontend
      $fileData = $this->getFileDataById($fileId, $uploadInfo, $copyResult);

      return [
        'location' => isset($result) ? $result['Location'] : null,
        'bucket' => isset($result) ? $result['Bucket'] : $this->bucket,
        'key' => $key,
        'etag' => isset($result) ? $result['ETag'] : ($copyResult['etag'] ?? null),
        'fileData' => $fileData
      ];
    } catch (UploadRefusal $e) {
      // Already classified — let the route answer with its status + code.
      throw $e;
    } catch (AwsException $e) {
      // The S3 completeMultipartUpload call itself failed. 4xx (InvalidPart,
      // NoSuchUpload after expiry, SignatureDoesNotMatch) is deterministic —
      // retrying re-sends a doomed request; 5xx/no-response is worth another
      // attempt. Same classification as create.
      error_log(
        'AWS Error completing multipart upload: ' . $e->getAwsErrorCode() .
        ' (http ' . (string)$e->getStatusCode() . '): ' . $e->getMessage()
      );
      throw self::refusalFromAws($e, 'complete');
    } catch (Exception $e) {
      // Detail to the log only — the refusal message travels to the client.
      error_log('Error completing multipart upload: ' . $e->getMessage());
      throw new UploadRefusal('internal', 500, 'failed to complete multipart upload');
    }
  }

  /**
   * Whether a completed upload is an image: by its declared type, or by its
   * first bytes when the declared type says otherwise.
   *
   * @throws UploadRefusal when the head cannot be read (fails closed: bytes
   *         nobody looked at are never published as a plain download)
   */
  private function isImageUpload(string $key, string $declaredType): bool
  {
    if (str_starts_with(strtolower($declaredType), 'image/')) {
      return true;
    }
    try {
      $head = $this->s3Client->getObject([
        'Bucket' => $this->bucket,
        'Key' => $key,
        'Range' => 'bytes=0-4095',
      ]);
    } catch (AwsException $e) {
      error_log('S3Multipart: could not read the upload head to sniff its type: ' . $e->getMessage());
      throw new UploadRefusal('upstream-unavailable', 503, 'failed to read upload from storage');
    }
    $sniffed = (new finfo(FILEINFO_MIME_TYPE))->buffer((string)$head['Body']);
    return is_string($sniffed) && str_starts_with($sniffed, 'image/');
  }

  /**
   * Finish an image upload through MultimediaUpload, the pipeline small
   * uploads take, instead of copying the original to final storage. It
   * validates, strips private metadata (a no-transform upload that carries
   * any is refused), stores the row and sends the upload webhook itself.
   *
   * The pipeline names the file itself, so the filename guard in
   * completeMultipartUpload cannot recognise a retried completion. Instead
   * the stored file's id goes into a small record object once the pipeline
   * succeeds, and a lock per upload makes a re-drive that arrives while the
   * first completion is still processing wait for it, then find that id.
   * The upload object is left in place, as the copy path leaves it.
   *
   * @param mixed $s3Result The S3 completion result, or null on a re-drive
   * @throws UploadRefusal on every failure
   */
  private function completeImageUpload(string $key, array $uploadInfo, string $userNpub, string $userUuid, $s3Result): array
  {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/MultimediaUpload.class.php';
    require_once $_SERVER['DOCUMENT_ROOT'] . '/api/v2/helper_functions.php';

    // GET_LOCK names are capped at 64 characters. The connection is
    // persistent, so a lock a fatal error left on this connection is cleared
    // first (one left on another worker's connection times the wait out). The
    // wait stays under the ~100 s an upstream proxy allows, so a waiter
    // answers 503 itself rather than leaving a busy worker behind a timeout.
    $lockName = $this->db->real_escape_string('mp-image:' . substr(hash('sha256', $key), 0, 48));
    $this->db->query('SELECT RELEASE_ALL_LOCKS()');
    $locked = $this->db->query("SELECT GET_LOCK('{$lockName}', 60) AS l");
    $lockRow = $locked ? $locked->fetch_assoc() : null;
    if ((int)($lockRow['l'] ?? 0) !== 1) {
      throw new UploadRefusal('upstream-unavailable', 503, 'the upload is still being completed');
    }

    $tmpPath = false;
    try {
      $recorded = $this->recordedImageRow($key, $userUuid);
      if ($recorded !== null) {
        error_log('S3Multipart: image complete is a no-op, file already recorded: ' . substr(basename($key), 0, 16));
        $fileData = $this->getFileDataById((int)$recorded['id'], $uploadInfo, [
          'filename' => $recorded['image'],
          'mimeType' => $recorded['mime_type'],
          'fileSize' => $recorded['file_size'],
        ]);
        $fileData['url'] = (new MediaUrlGenerator(true))->mediaURL(
          $recorded['image'],
          explode('/', (string)$recorded['mime_type'])[0]
        );
        return $this->imageCompleteResult($key, $s3Result, $fileData);
      }

      $tmpPath = tempnam(sys_get_temp_dir(), 'mp_image_');
      if ($tmpPath === false) {
        throw new UploadRefusal('internal', 500, 'failed to prepare the image');
      }
      try {
        $this->s3Client->getObject(['Bucket' => $this->bucket, 'Key' => $key, 'SaveAs' => $tmpPath]);
      } catch (AwsException $e) {
        error_log('S3Multipart: could not download the image upload: ' . $e->getMessage());
        throw new UploadRefusal('upstream-unavailable', 503, 'failed to read upload from storage');
      }

      // A type the pipeline does not take (camera RAW, PSD, a format outside
      // the plan) is refused for good here: inside the pipeline it would end
      // as a retryable 500, re-driven and re-downloaded every time.
      $account = Account::fromUuid($userUuid, $this->db);
      try {
        detectFileExt($tmpPath, $account !== null ? $account->getAccountLevelInt() : 0);
      } catch (InvalidArgumentException $e) {
        throw new UploadRefusal('bad-request', 415, 'This image type is not supported');
      }

      $metadata = is_array($uploadInfo['metadata'] ?? null) ? $uploadInfo['metadata'] : [];
      $upload = new MultimediaUpload($this->db, new S3Service($this->awsConfig), true, $userNpub, $this->awsConfig, $userUuid);
      $upload->setRawFiles([[
        'input_name' => 'file',
        'name' => $uploadInfo['filename'],
        'type' => $uploadInfo['contentType'],
        'tmp_name' => $tmpPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($tmpPath),
      ]]);
      $upload->setUppyMetadata($metadata);
      [$ok, $status, $message] = $upload->uploadFiles();
      if (!$ok) {
        // The same refusal the small-upload path gives for this file: a 4xx
        // is permanent (validation, private metadata), anything else retryable.
        $status = (int)$status;
        $code = match (true) {
          $status === 413 => 'quota-exceeded',
          $status === 403 => 'not-eligible',
          $status >= 400 && $status < 500 => 'bad-request',
          default => 'internal',
        };
        throw new UploadRefusal($code, $status >= 400 && $status < 600 ? $status : 500, (string)$message);
      }
      $files = $upload->getUploadedFiles();
      if (empty($files)) {
        throw new UploadRefusal('internal', 500, 'image upload stored no file');
      }
      $fileData = createSuccessResponse([$files[0]])['fileData'];
      $this->markImageRecorded($key, (int)$fileData['id']);
      return $this->imageCompleteResult($key, $s3Result, $fileData);
    } catch (UploadRefusal $e) {
      throw $e;
    } catch (\Throwable $e) {
      error_log('S3Multipart: image complete failed: ' . $e->getMessage());
      throw new UploadRefusal('internal', 500, 'failed to complete the image upload');
    } finally {
      if ($tmpPath !== false && is_file($tmpPath)) {
        @unlink($tmpPath);
      }
      $this->db->query("SELECT RELEASE_LOCK('{$lockName}')");
    }
  }

  /** The completion answer, shaped like the copy path's. */
  private function imageCompleteResult(string $key, $s3Result, array $fileData): array
  {
    return [
      'location' => $s3Result['Location'] ?? null,
      'bucket' => $s3Result['Bucket'] ?? $this->bucket,
      'key' => $key,
      'etag' => $s3Result['ETag'] ?? null,
      'fileData' => $fileData,
    ];
  }

  /** Where an image upload's stored file id is recorded: outside the
   *  uploads/ prefix, one small object per upload key. */
  private static function imageRecordKey(string $key): string
  {
    return 'recorded/' . hash('sha256', $key);
  }

  /**
   * The row an earlier completion of this upload stored, from the file id it
   * recorded. Null when none was recorded, or the row is gone or belongs to
   * someone else (then the upload is processed afresh).
   *
   * @throws UploadRefusal when the record cannot be read (a blip must not
   *         turn into a second copy of the file)
   */
  private function recordedImageRow(string $key, string $userUuid): ?array
  {
    try {
      $record = $this->s3Client->getObject(['Bucket' => $this->bucket, 'Key' => self::imageRecordKey($key)]);
    } catch (AwsException $e) {
      if ($e->getAwsErrorCode() === 'NoSuchKey' || $e->getStatusCode() === 404) {
        return null;
      }
      error_log('S3Multipart: could not read the image upload record: ' . $e->getMessage());
      throw new UploadRefusal('upstream-unavailable', 503, 'failed to read upload from storage');
    }
    $fileId = (int)trim((string)$record['Body']);
    if ($fileId <= 0) {
      return null;
    }
    try {
      // get() throws when the row is gone (deleted since).
      $row = $this->usersImages->get($fileId);
    } catch (\Throwable $e) {
      return null;
    }
    return is_array($row) && ($row['user_uuid'] ?? '') === $userUuid ? $row : null;
  }

  /**
   * Record the stored file's id for recordedImageRow. Best effort: the file
   * is stored either way, and a failure only costs a retry its no-op.
   */
  private function markImageRecorded(string $key, int $fileId): void
  {
    try {
      $this->s3Client->putObject([
        'Bucket' => $this->bucket,
        'Key' => self::imageRecordKey($key),
        'Body' => (string)$fileId,
        'ContentType' => 'text/plain',
      ]);
    } catch (\Throwable $e) {
      error_log('S3Multipart: could not record the image upload: ' . $e->getMessage());
    }
  }

  /**
   * Make a value safe to send as an `x-amz-meta-*` header to R2.
   *
   * HTTP header values are ASCII-only, and the value we SIGN must survive the
   * receiver's canonicalization byte-for-byte or the SigV4 signature check
   * fails. Two normalizations bite here:
   *
   *  - R2 RFC 2047-decodes every `x-amz-meta-*` value on ingest
   *    (https://developers.cloudflare.com/r2/api/s3/extensions/), so raw
   *    non-ASCII bytes are not what R2 ends up hashing.
   *  - SigV4 canonical headers trim the value and collapse runs of whitespace,
   *    so leading/trailing or doubled spaces sign one way and arrive another.
   *
   * Real S3 tolerates both; R2 rejects them with SignatureDoesNotMatch, which
   * this class swallowed into a bare `false` → an opaque 500 with the upload
   * never starting. Any value that is not already canonical is therefore sent
   * as an RFC 2047 encoded-word: base64 is pure ASCII with no whitespace, so
   * signer and receiver agree, and R2 decodes it back to Unicode for storage.
   *
   * @param string $value Raw metadata value
   * @return string Value safe to sign and send
   */
  private static function encodeMetaValue(string $value): string
  {
    if ($value === '') {
      return '';
    }
    // Printable-ASCII tokens joined by exactly one space: unchanged by both
    // RFC 2047 decoding (no encoded-word) and SigV4 whitespace collapsing.
    if (preg_match('/^[\x21-\x7E]+(?: [\x21-\x7E]+)*$/D', $value) === 1) {
      return $value;
    }
    return '=?UTF-8?B?' . base64_encode($value) . '?=';
  }

  /**
   * Inverse of encodeMetaValue for values read back off an object.
   *
   * Needed even for values this class never encoded: R2 RFC 2047-ENCODES any
   * stored metadata containing Unicode before rendering it in a response, so a
   * filename with non-ASCII comes back as a literal `=?UTF-8?B?...?=` and would
   * otherwise be written to the DB — and shown as the media title — verbatim.
   *
   * Only decodes when the value actually carries an encoded-word, so a plain
   * value that happens to contain `=?` is passed through untouched.
   *
   * @param string $value Metadata value as returned by R2
   * @return string Decoded value
   */
  private static function decodeMetaValue(string $value): string
  {
    if (preg_match('/=\?[^?]+\?[BbQq]\?[^?]*\?=/', $value) !== 1) {
      return $value;
    }
    return mb_decode_mimeheader($value);
  }

  /**
   * Generate unique key for upload — strictly uuid-prefixed (the stable identity
   * every account has). `uploads/{uuid}/{nanoid}.{ext}`.
   *
   * @param string $filename Original filename
   * @param string $userUuid Owner's stable uuid
   * @param string $mimeType MIME type of the file
   * @return string Unique key
   */
  private function generateUploadKey(string $filename, string $userUuid, string $mimeType): string
  {
    // Get the correct extension from MIME type using our utils function
    $accountLevel = (int)($_SESSION['acctlevel'] ?? 0);
    $allowedMimes = getAllowedMimesArray($accountLevel);
    $fileExtension = $allowedMimes[$mimeType] ?? null;

    // Fallback to original filename extension if MIME type not found
    if (!$fileExtension) {
      $fileExtension = pathinfo($filename, PATHINFO_EXTENSION);
      error_log("Warning: MIME type '$mimeType' not found in allowed types, using original extension: $fileExtension");
    }

    $nanoid = getUniqueNanoId();
    $finalFilename = $fileExtension ? "{$nanoid}." . strtolower($fileExtension) : $nanoid;
    return "uploads/{$userUuid}/" . $finalFilename;
  }

  /**
   * Validate the caller owns this upload by its key prefix. Staging keys are
   * minted STRICTLY uuid-prefixed (generateUploadKey), so ownership is the stable
   * uuid and nothing else. The trailing slash is required so a sibling prefix
   * (`uploads/{uuid}EVIL/…`) can't pass, and an empty uuid never matches.
   *
   * @param string $key Object key
   * @param string $userUuid Owner's stable uuid
   * @return bool True if the caller owns the upload
   */
  private function validateUserOwnership(string $key, string $userUuid): bool
  {
    return $userUuid !== '' && str_starts_with($key, "uploads/{$userUuid}/");
  }

  /**
   * Get upload info from S3 metadata (replaces session storage)
   * 
   * @param string $uploadId Upload ID (not used but kept for API compatibility)
   * @param string $key Object key  
   * @return array|false Upload info matching original session structure
   */
  private function getUploadInfoFromS3(string $uploadId, string $key)
  {
    try {
      // Get the completed object's metadata which contains our original upload info
      $objectMetadata = $this->s3Service->getObjectMetadata($this->bucket, $key);

      if (!$objectMetadata || !isset($objectMetadata['Metadata'])) {
        error_log("No metadata found for object: " . substr($key, 0, 10));
        return false;
      }

      $metadata = $objectMetadata['Metadata'];

      // Extract the user prefix from the key path as a fallback. Keys are now
      // uuid-prefixed (uploads/{uuid}/...), but a key minted before the cutover
      // is npub-prefixed — so this segment is the uuid for new uploads and the
      // npub for old ones. The S3 metadata (user-uuid / user-npub) is the
      // reliable source; the path is only used when metadata is missing.
      $pathParts = explode('/', $key);
      $userPrefixFromPath = (count($pathParts) >= 3 && $pathParts[0] === 'uploads') ? $pathParts[1] : '';
      // A pre-cutover key is npub-prefixed; a post-cutover key is uuid-prefixed.
      // Only treat the path segment as a uuid when it is NOT an npub — otherwise
      // a legacy npub prefix would short-circuit storeInDatabase's resolver and
      // land the npub in users_images.user_uuid, corrupting ownership.
      $prefixIsNpub = str_starts_with($userPrefixFromPath, 'npub1');

      // Reconstruct the original session structure
      // decodeMetaValue on the way out: R2 RFC 2047-encodes any stored metadata
      // containing Unicode before returning it, and `filename` becomes the
      // media title downstream (storeInDatabase), so an undecoded value would
      // be persisted and shown to the user as `=?UTF-8?B?...?=`.
      return [
        'key' => $key,
        'filename' => isset($metadata['original-filename'])
          ? self::decodeMetaValue($metadata['original-filename'])
          : basename($key),
        'contentType' => $objectMetadata['ContentType'] ?? 'application/octet-stream',
        'userNpub' => $metadata['user-npub'] ?? ($prefixIsNpub ? $userPrefixFromPath : ''),
        // uuid is the owner identity. Prefer the metadata; fall back to the path
        // segment ONLY when it's a uuid (new key). For a legacy npub-prefixed key
        // leave this empty so storeInDatabase resolves npub→uuid via the resolver.
        'userUuid' => $metadata['user-uuid'] ?? ($prefixIsNpub ? '' : $userPrefixFromPath),
        'metadata' => isset($metadata['metadata'])
          ? json_decode(self::decodeMetaValue($metadata['metadata']), true)
          : [],
        'createdAt' => isset($metadata['upload-time']) ? (int)$metadata['upload-time'] : time()
      ];
    } catch (Exception $e) {
      error_log('Error getting upload info from S3: ' . $e->getMessage());
      return false;
    }
  }

  /**
   * Copy completed upload to final storage bucket and return new filename
   * 
   * @param string $key Source object key
   * @param array $uploadInfo Upload information
   * @return array|false Array with new filename and metadata, or false on failure
   */
  private function copyToFinalStorage(string $key, array $uploadInfo)
  {
    try {
      // Get object metadata from upload bucket
      $metadata = $this->s3Service->getObjectMetadata($this->bucket, $key);
      if (!$metadata) {
        throw new Exception("Failed to get object metadata from upload bucket");
      }

      // Extract the existing filename from the upload key (reuse the same filename)
      $originalFilename = $uploadInfo['filename'];
      $mimeType = $metadata['ContentType'];
      
      // Extract filename from the key path (uploads/{uuid}/filename.ext)
      $keyParts = explode('/', $key);
      $newFilename = end($keyParts); // Get the last part which is the filename

      // Destination prefix is uuid-keyed (an email account has no npub). The
      // prefix is cosmetic for serving — S3Service::getR2BucketAndObjectNames
      // basenames the key, so the final object + CDN URL are filename-only.
      $destinationKey = "uploads/{$uploadInfo['userUuid']}/{$newFilename}";

      // Copy to final R2 storage (pro account = true as specified)
      $copyResult = $this->s3Service->copyToFinalR2Storage(
        $this->bucket,  // source bucket
        $key,           // source key
        $destinationKey, // destination key with path
        $mimeType,      // mime type
        true,           // professional account
        // Same signed-header hazard as createMultipartUpload: these ride the
        // CopyObject request as x-amz-meta-* and must canonicalize unchanged.
        array_map([self::class, 'encodeMetaValue'], [
          'original-filename' => $originalFilename,
          'npub' => $uploadInfo['userNpub'],
          'file-size' => (string)$metadata['ContentLength'],
          'upload-method' => 'multipart-s3'
        ])
      );

      if (!$copyResult) {
        throw new Exception("Failed to copy to final R2 storage");
      }

      return [
        'filename' => $newFilename,
        'fileSize' => $metadata['ContentLength'],
        'mimeType' => $mimeType,
        'etag' => $metadata['ETag'],
        'destinationKey' => $destinationKey,
        'checksum_sha256' => $copyResult['checksum_sha256'] ?? null
      ];
    } catch (Exception $e) {
      error_log('Error copying to final storage: ' . $e->getMessage());
      return false;
    }
  }

  /**
   * Store upload information in database
   * 
   * @param array $uploadInfo Upload information
   * @param array $fileData File data from copy operation
   * @return int|false Insert ID on success, false on failure
   */
  private function storeInDatabase(array $uploadInfo, array $fileData)
  {
    try {
      // Handle folder information from metadata
      $folder_id = null;
      $folder_name = null;

      // Extract folder information from metadata if present
      if (!empty($uploadInfo['metadata']['folderName'])) {
        $folder_name = json_decode($uploadInfo['metadata']['folderName']) ?? '';
      }

      // Resolve the owner uuid: the upload now carries it directly (uuid-keyed),
      // falling back to resolving it from the npub for a pre-cutover upload.
      $userUuid = !empty($uploadInfo['userUuid'])
        ? $uploadInfo['userUuid']
        : resolveOwnerUuid($this->usersImages->getDb(), $uploadInfo['userNpub']);
      if ($userUuid === null || $userUuid === '') {
        throw new Exception('Unable to resolve user uuid for multipart upload');
      }

      // Find or create folder if we have folder information. Folders are keyed by
      // the stable uuid (findFolderByNameOrCreate resolves owner→uuid), so the
      // uuid works for npub and email-only accounts alike. The magic Home name
      // (any locale's label) is the virtual root — never a real folder row
      // (nostr.build#101).
      if (!empty($folder_name) && !isHomeFolderName($folder_name)) {
        try {
          $folder_id = $this->usersImagesFolders->findFolderByNameOrCreate($userUuid, $folder_name);
        } catch (Exception $e) {
          error_log('Error finding/creating folder: ' . $e->getMessage());
          // Continue without folder if there's an error
        }
      }
      // users_images is keyed by the stable user_uuid; the legacy `usernpub`
      // column was dropped from the table in the npub→uuid re-key, so inserting
      // it here threw "Unknown column 'usernpub'" and left the file copied to
      // final storage with no DB row. The npub stays available via $uploadInfo
      // for the upload webhook below.
      $insertId = $this->usersImages->insert([
        'user_uuid' => $userUuid,
        'sha256_hash' => null, // $fileData['checksum_sha256'] ?: $fileData['etag'], // Use actual SHA256 checksum from R2, fallback to ETag
        'image' => $fileData['filename'],
        'file_size' => $fileData['fileSize'],
        'flag' => 0, // Private by default
        'folder_id' => $folder_id,
        'mime_type' => $fileData['mimeType'],
        'title' => $uploadInfo['filename'], // Keep original filename as title
        'media_width' => 0, // TODO: Extract from metadata if image/video
        'media_height' => 0, // TODO: Extract from metadata if image/video
        'blurhash' => null // TODO: Generate blurhash if image
      ]);

      if ($insertId) {
        $folderInfo = $folder_id ? " in folder ID $folder_id" : " (no folder)";
        $filenameShort = substr($fileData['filename'], 0, 10);
        $userNpubShort = substr($uploadInfo['userNpub'], 0, 10);
        error_log("Stored multipart upload in database: ID $insertId, filename: {$filenameShort} for user: {$userNpubShort}$folderInfo");
        // Send upload hook
        // We only accept two types now, video or archive, TODO: Update for new types
        $fileType = str_starts_with($fileData['mimeType'], 'video/') ? 'video' : 'archive';
        // Every non-video file is served from d.nostr.build, which withholds unscanned files (403), so each one must
        // be queued whatever its size: a size cap here left large uploads blocked forever.
        $doVirusScan = in_array($fileType, ['archive', 'document', 'text', 'other']);
        $nameWithoutExtension = pathinfo($fileData['filename'], PATHINFO_FILENAME);
        $this->uploadWebhook->createPayload(
          fileHash: $nameWithoutExtension,
          fileName: $fileData['filename'],
          fileSize: $fileData['fileSize'],
          fileMimeType: $fileData['mimeType'],
          fileUrl: $this->generateCdnUrl($fileData['filename'], $fileData['mimeType']),
          fileType: $fileType,
          shouldTranscode: false,
          uploadAccountType: 'subscriber',
          uploadTime: time(),
          uploadedFileInfo: $_SERVER['CLIENT_REQUEST_INFO'] ?? null,
          uploadNpub: $uploadInfo['userNpub'] ?? null,
          uploadUserUUID: $uploadInfo['userUuid'] ?? null,
          fileOriginalUrl: null,
          doVirusScan: $doVirusScan,
          orginalSha256Hash: $fileData['checksum_sha256'] ?? null,
          currentSha256Hash: $fileData['checksum_sha256'] ?? null,
        );
        $this->uploadWebhook->sendPayload();
        return $insertId;
      }

      return false;
    } catch (Exception $e) {
      error_log('Error storing in database: ' . $e->getMessage());
      return false;
    }
  }

  /**
   * Get file data by ID for frontend
   * 
   * @param int $fileId File ID
   * @param array $uploadInfo Upload information
   * @param array $copyResult Copy result data
   * @return array File data structure
   */
  private function getFileDataById(int $fileId, array $uploadInfo, array $copyResult): array
  {
    try {
      // Get file from database
      $fileRecord = $this->usersImages->get($fileId);

      // Return file data in the format expected by frontend
      return [
        'id' => (string)$fileRecord['id'],
        'name' => $fileRecord['image'],
        'title' => $fileRecord['title'] ?? $fileRecord['image'],
        'description' => $fileRecord['description'] ?? '',
        'mime' => $fileRecord['mime_type'],
        'media_type' => explode('/', $fileRecord['mime_type'])[0], // 'image', 'video', etc.
        'size' => (int)$fileRecord['file_size'],
        'width' => (int)($fileRecord['media_width'] ?? 0),
        'height' => (int)($fileRecord['media_height'] ?? 0),
        'url' => $this->generateCdnUrl($fileRecord['image'], $fileRecord['mime_type']),
        'folder' => $fileRecord['folder_id'] ? $this->getFolderName($fileRecord['folder_id']) : '',
        'created_at' => $fileRecord['created_at'] ?? date('Y-m-d H:i:s'),
        'flag' => (int)$fileRecord['flag'],
        'blurhash' => $fileRecord['blurhash']
      ];
    } catch (Exception $e) {
      error_log('Error getting file data: ' . $e->getMessage());

      // Fallback if database record not found - use copy result data
      return [
        'id' => (string)$fileId,
        'name' => $copyResult['filename'],
        'title' => $uploadInfo['filename'],
        'description' => '',
        'mime' => $copyResult['mimeType'],
        'media_type' => explode('/', $copyResult['mimeType'])[0],
        'size' => (int)$copyResult['fileSize'],
        'width' => 0,
        'height' => 0,
        'url' => $this->generateCdnUrl($copyResult['filename'], $copyResult['mimeType']),
        'folder' => '',
        'created_at' => date('Y-m-d H:i:s'),
        'flag' => 0,
        'blurhash' => null
      ];
    }
  }

  /**
   * Get the correct CDN URL based on media type
   * 
   * @param string $filename Filename
   * @param string $mimeType MIME type
   * @return string CDN URL
   */
  private function generateCdnUrl(string $filename, string $mimeType): string
  {
    $mediaType = explode('/', $mimeType)[0];

    switch ($mediaType) {
      case 'video':
        return "https://v.nostr.build/{$filename}";
      case 'audio':
        // Served from the audio host: the data host has no audio (a 404).
        return (new MediaUrlGenerator(true))->mediaURL($filename, 'audio');
      case 'image':
      default:
        return "https://d.nostr.build/{$filename}";
    }
  }

  /**
   * Get folder name by ID
   * 
   * @param int $folderId Folder ID
   * @return string Folder name
   */
  private function getFolderName(int $folderId): string
  {
    // This would need to be implemented based on your folder structure
    // For now, return empty string
    return $this->usersImagesFolders->getFolderNameById($this->userNpub, $folderId);
  }

  /**
   * Check if object exists in S3 upload bucket
   * 
   * @param string $key Object key
   * @return bool True if object exists
   */
  private function checkS3ObjectExists(string $key): bool
  {
    try {
      $this->s3Client->headObject([
        'Bucket' => $this->bucket,
        'Key' => $key
      ]);
      return true;
    } catch (AwsException $e) {
      if ($e->getAwsErrorCode() === 'NotFound') {
        return false;
      }
      // Re-throw other AWS errors
      throw $e;
    }
  }

  /**
   * Check completion status with comprehensive S3 and database validation
   * 
   * @param string $key Object key
   * @param string $userNpub User's npub
   * @return array Completion status with action needed
   */
  public function checkForCompletedUpload(string $key, string $userNpub): ?array
  {
    try {
      // Extract filename from key (uploads/npub/filename.ext -> filename.ext)
      $filename = basename($key);
      $filenameShort = substr($filename, 0, 10);
      $userNpubShort = substr($userNpub, 0, 10);
      
      // Step 1: Check if file exists in database (fully completed)
      $dbFile = $this->usersImages->findByFilenameAndUser($filename, $userNpub);
      
      if ($dbFile) {
        error_log("Found completed multipart upload in database: {$filenameShort} for user: {$userNpubShort}");
        
        // Return file data - fully completed
        return [
          'status' => 'fully_completed',
          'id' => (string)$dbFile['id'],
          'name' => $dbFile['image'],
          'title' => $dbFile['title'] ?? $dbFile['image'],
          'description' => $dbFile['description'] ?? '',
          'mime' => $dbFile['mime_type'],
          'media_type' => explode('/', $dbFile['mime_type'])[0],
          'size' => (int)$dbFile['file_size'],
          'width' => (int)($dbFile['media_width'] ?? 0),
          'height' => (int)($dbFile['media_height'] ?? 0),
          'url' => $this->generateCdnUrl($dbFile['image'], $dbFile['mime_type']),
          'folder' => $dbFile['folder_id'] ? $this->getFolderName($dbFile['folder_id']) : '',
          'created_at' => $dbFile['created_at'] ?? date('Y-m-d H:i:s'),
          'flag' => (int)$dbFile['flag'],
          'blurhash' => $dbFile['blurhash'],
          'associated_notes' => $dbFile['associated_notes'] ?? ''
        ];
      }
      
      // Step 2: Check if object exists in S3 upload bucket (uploaded but not processed)
      if ($this->checkS3ObjectExists($key)) {
        error_log("Found completed S3 object but not in database: {$filenameShort} for user: {$userNpubShort} - triggering re-completion");
        
        // Get upload info from S3 metadata to prepare for re-completion
        $uploadInfo = $this->getUploadInfoFromS3('', $key); // uploadId not needed for this call
        
        if ($uploadInfo) {
          // Return status indicating we need to re-trigger completion
          return [
            'status' => 's3_completed_needs_processing',
            'key' => $key,
            'uploadInfo' => $uploadInfo,
            'filename' => $filename
          ];
        }
      }
      
      // Step 3: Neither in DB nor S3 - truly not completed
      return null;
      
    } catch (Exception $e) {
      error_log('Error checking for completed upload: ' . $e->getMessage());
      return null;
    }
  }

}
