<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/HmacAuthMiddleware.class.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/LegacyBlacklist.class.php';

require $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * PhotoDNA match hold (Worker -> PHP via HMAC, no admin actor).
 *
 * On a strong PhotoDNA match the upload manager calls the admin Worker, which
 * holds the uploader here before anyone has looked: an npub blacklist row with
 * reason PDNA_HOLD. The blacklist blocks every upload path (UploadValidator,
 * S3Multipart, blossom via upload_eligible, GIF contributions). A moderator
 * then confirms the match (the normal CSAM ban adds its own row) or clears it
 * (release removes the PDNA_HOLD row and nothing else).
 *
 * Internal: only the admin Worker holds the HMAC secret for these calls, and
 * neither Worker proxy maps a browser path onto /internal/*.
 *
 *   POST /api/v2/internal/pdna/hold     {npub}  -> {ok, added}
 *   POST /api/v2/internal/pdna/release  {npub}  -> {ok, removed}
 */

const PDNA_HOLD_REASON = 'PDNA_HOLD';

function pdnaJson(Response $response, int $status, array $body): Response
{
  $response->getBody()->write(json_encode($body));
  return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
}

/** The npub from the JSON body, or '' when absent or not an npub. */
function pdnaNpub(Request $request): string
{
  $data = json_decode((string) $request->getBody(), true);
  $npub = is_array($data) ? trim((string) ($data['npub'] ?? '')) : '';
  return preg_match('/^npub1[02-9ac-hj-np-z]{58}$/', $npub) === 1 ? $npub : '';
}

$app->group('/internal/pdna', function (RouteCollectorProxy $group) {
  // Idempotent: a second hold for the same npub adds nothing.
  $group->post('/hold', function (Request $request, Response $response) {
    global $link;
    $npub = pdnaNpub($request);
    if ($npub === '') return pdnaJson($response, 400, ['ok' => false, 'error' => 'npub required']);
    try {
      $stmt = $link->prepare('SELECT 1 FROM blacklist WHERE npub = ? AND reason = ? LIMIT 1');
      $reason = PDNA_HOLD_REASON;
      $stmt->bind_param('ss', $npub, $reason);
      $stmt->execute();
      $exists = $stmt->get_result()->fetch_assoc() !== null;
      $stmt->close();
      if ($exists) return pdnaJson($response, 200, ['ok' => true, 'added' => 0]);
      (new LegacyBlacklist($link))->add($npub, null, null, PDNA_HOLD_REASON);
      return pdnaJson($response, 200, ['ok' => true, 'added' => 1]);
    } catch (\Throwable $e) {
      error_log('internal/pdna/hold error: ' . $e->getMessage());
      return pdnaJson($response, 500, ['ok' => false, 'error' => 'hold failed']);
    }
  });

  // Removes only this npub's PDNA_HOLD rows: a real ban (any other reason) stays.
  $group->post('/release', function (Request $request, Response $response) {
    global $link;
    $npub = pdnaNpub($request);
    if ($npub === '') return pdnaJson($response, 400, ['ok' => false, 'error' => 'npub required']);
    try {
      $stmt = $link->prepare('DELETE FROM blacklist WHERE npub = ? AND reason = ?');
      $reason = PDNA_HOLD_REASON;
      $stmt->bind_param('ss', $npub, $reason);
      $stmt->execute();
      $removed = $stmt->affected_rows;
      $stmt->close();
      return pdnaJson($response, 200, ['ok' => true, 'removed' => max(0, (int) $removed)]);
    } catch (\Throwable $e) {
      error_log('internal/pdna/release error: ' . $e->getMessage());
      return pdnaJson($response, 500, ['ok' => false, 'error' => 'release failed']);
    }
  });
})->add(new HmacAuthMiddleware());
