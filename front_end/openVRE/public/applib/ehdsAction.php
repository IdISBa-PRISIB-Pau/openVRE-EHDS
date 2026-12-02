<?php

require __DIR__ . "/../../config/bootstrap.php";

redirectOutside();

// HDAB reviewer downloads a requested file (read-only, audited, always as attachment)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['op'] ?? '') === 'review_file') {
    ehdsStreamForReview((string) ($_GET['request'] ?? ''), (string) ($_GET['file'] ?? ''));
    exit;
}

// HDAB reviewer downloads a supporting document of a permit application (audited, attachment)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['op'] ?? '') === 'permit_doc') {
    ehdsStreamApplicationDoc((string) ($_GET['permit'] ?? ''), (string) ($_GET['kind'] ?? ''));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$op = (string) ($_POST['op'] ?? '');
$back = 'researcher';

try {
    ehdsCheckCsrf();

    switch ($op) {
        // data holder
        case 'dataset_upload':
            $back = 'holder';
            $dataset = ehdsHolderUpload($_POST, $_FILES);
            ehdsFlash('success', "Dataset '{$dataset['title']}' staged for HDAB review (" . count($dataset['files']) . " file(s)).");
            break;

        case 'dataset_withdraw':
            $back = 'holder';
            ehdsWithdrawDataset((string) ($_POST['dataset_id'] ?? ''));
            ehdsFlash('success', "Dataset withdrawn.");
            break;

        // HDAB
        case 'dataset_decide':
            $back = 'hdab';
            ehdsDecideDataset((string) ($_POST['dataset_id'] ?? ''), (string) ($_POST['decision'] ?? ''), sanitizeString($_POST['note'] ?? ''), (string) ($_POST['preparation'] ?? ''));
            ehdsFlash('success', "Dataset decision saved.");
            break;

        case 'permit_decide':
            $back = 'hdab';
            ehdsDecidePermit((string) ($_POST['permit_id'] ?? ''), (string) ($_POST['decision'] ?? ''), $_POST);
            ehdsFlash('success', "Permit decision saved.");
            break;

        case 'permit_revoke':
            $back = 'hdab';
            ehdsRevokePermit((string) ($_POST['permit_id'] ?? ''), sanitizeString($_POST['reason'] ?? ''));
            ehdsFlash('success', "Permit revoked and dataset links removed.");
            break;

        case 'release_decide':
            $back = 'hdab';
            ehdsDecideRelease((string) ($_POST['request_id'] ?? ''), (string) ($_POST['decision'] ?? ''), sanitizeString($_POST['comment'] ?? ''), !empty($_POST['confirm_non_personal']));
            ehdsFlash('success', "Release decision saved.");
            break;

        // researcher
        case 'permit_request':
            $permitId = ehdsRequestPermit($_POST, $_FILES);
            ehdsFlash('success', "Permit application $permitId submitted to the HDAB.");
            break;

        case 'permit_attach':
            $linked = ehdsAttachPermit((string) ($_POST['permit_id'] ?? ''));
            ehdsFlash('success', "$linked dataset file(s) are now available read-only in your project under 'ehds'.");
            break;

        case 'release_request':
            $requestId = ehdsRequestRelease((array) ($_POST['file_ids'] ?? []), (string) ($_POST['justification'] ?? ''));
            ehdsFlash('success', "Release request $requestId submitted to the HDAB.");
            break;

        default:
            throw new UnexpectedValueException("Unknown operation.");
    }
} catch (\Throwable $e) {
    ehdsFlash('danger', $e->getMessage());
}

redirect($GLOBALS['BASEURL'] . "ehds/$back.php");
