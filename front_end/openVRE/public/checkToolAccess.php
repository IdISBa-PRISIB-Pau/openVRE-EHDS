<?php

// Internal endpoint called by apache/check_tool_access.lua: load only the DB layer, not the full bootstrap (session, redirects)
require_once __DIR__ . "/../vendor/autoload.php";
require_once __DIR__ . "/phplib/db.inc.php";

if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    http_response_code(403);
    exit;
}

$project_id = $_GET['project'] ?? '';
$user_email = $_GET['user']    ?? '';
$segment    = $_GET['segment'] ?? '';

if (!$project_id) {
    http_response_code(400);
    exit;
}

if (!$user_email) {
    http_response_code(403);
    exit;
}

/** @var ?OpenVRE\User $userDoc */
$userDoc = $GLOBALS['usersCol']->findOne(['_id' => $user_email], ['projection' => ['internalId' => 1]]);
if (is_null($userDoc)) {
    http_response_code(403);
    exit;
}

$userInternalId = $userDoc->getInternalId();

$projectExists = $GLOBALS['filesCol']->findOne(['owner' => $userInternalId, 'project' => $project_id], ['projection' => ['_id' => 1]]) !== null;

if (!$projectExists) {
    http_response_code(403);
    exit;
}

// EHDS: interactive tools in a permit-bound project need an active permit that names the user and the tool
$permits = iterator_to_array($GLOBALS['ehdsPermitsCol']->find([
    'projectCode' => $project_id,
    'ownerInternalId' => $userInternalId,
    'status' => ['$in' => ['approved', 'expired', 'revoked']],
]), false);

if ($permits) {
    $now = time();
    $granted = false;
    foreach ($permits as $permit) {
        $from = isset($permit['validFrom']) ? $permit['validFrom']->toDateTime()->getTimestamp() : PHP_INT_MAX;
        $to = isset($permit['validTo']) ? $permit['validTo']->toDateTime()->getTimestamp() : 0;
        if ($permit['status'] !== 'approved' || $now < $from || $now > $to || !in_array($user_email, (array) $permit['authorisedUsers'], true)) {
            continue;
        }
        foreach ((array) ($permit['allowedTools'] ?? []) as $toolId) {
            if ($toolId !== '' && str_starts_with($segment, $toolId)) {
                $granted = true;
            }
        }
    }

    if (!$granted) {
        http_response_code(403);
        exit;
    }
}

http_response_code(200);
