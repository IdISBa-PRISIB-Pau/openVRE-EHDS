<?php

require __DIR__ . "/../../config/bootstrap.php";

redirectOutside();

// HDAB reviewer downloads a requested file (read-only, audited, always as attachment)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['op'] ?? '') === 'review_file') {
    ehdsStreamForReview((string) ($_GET['request'] ?? ''), (string) ($_GET['file'] ?? ''));
    exit;
}

// HDAB reviewer downloads a file the researcher imported (audited, read-only, always as attachment)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['op'] ?? '') === 'import_file') {
    ehdsStreamImportForReview((string) ($_GET['file'] ?? ''));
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
$redirectTo = null;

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

        case 'dataset_classify':
            $back = 'holder';
            ehdsClassifyDataset((string) ($_POST['dataset_id'] ?? ''), $_POST);
            ehdsFlash('success', "Variable classification saved.");
            break;

        case 'dataset_remove_file':
            $back = 'holder';
            ehdsRemoveDatasetFile((string) ($_POST['dataset_id'] ?? ''), (string) ($_POST['file'] ?? ''));
            ehdsFlash('success', "File removed.");
            break;

        case 'dataset_resubmit':
            $back = 'holder';
            ehdsResubmitDataset((string) ($_POST['dataset_id'] ?? ''));
            ehdsFlash('success', "Dataset resubmitted to the HDAB.");
            break;

        // HDAB
        case 'dataset_decide':
            $back = 'hdab';
            $decision = (string) ($_POST['decision'] ?? '');
            $datasetId = (string) ($_POST['dataset_id'] ?? '');
            // keep what the HDAB entered, so a preview or an error does not wipe the form
            $_SESSION['ehds_draft'][$datasetId] = [
                'treat' => (array) ($_POST['treat'] ?? []),
                'param' => (array) ($_POST['param'] ?? []),
                'preparation' => (string) ($_POST['preparation'] ?? ''),
                'note' => (string) ($_POST['note'] ?? ''),
            ];
            if ($decision === 'preview' || $decision === 'treat') {
                $reports = ehdsTreatDataset($datasetId, $_POST, $decision === 'treat', sanitizeString($_POST['note'] ?? ''));
                foreach ($reports as $file => $r) {
                    $kb = $r['kBefore']['k'] ?? null;
                    $ka = $r['kAfter']['k'] ?? null;
                    $line = "$file: {$r['rows']} rows; k-anonymity " . ($kb ?? 'n/a') . " -> " . ($ka ?? 'n/a')
                        . "; rows in groups smaller than " . EHDS_DEFAULT_K . ": " . ($r['kBefore']['below_k_rows'] ?? 0) . " -> " . ($r['kAfter']['below_k_rows'] ?? 0)
                        . ($r['dropped'] ? "; removed: " . implode(', ', $r['dropped']) : '');
                    ehdsFlash($decision === 'treat' ? 'success' : 'info', ($decision === 'treat' ? "Published treated copy. " : "Preview, nothing changed. ") . $line);
                }
                if (!$reports) {
                    ehdsFlash($decision === 'treat' ? 'success' : 'info', $decision === 'treat' ? "Dataset published." : "Nothing to treat in this dataset.");
                }
            } else {
                ehdsDecideDataset($datasetId, $decision, sanitizeString($_POST['note'] ?? ''), (string) ($_POST['preparation'] ?? ''), $_POST);
                ehdsFlash('success', "Dataset decision saved.");
            }
            if ($decision !== 'preview') {
                unset($_SESSION['ehds_draft'][$datasetId]);
            }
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

        case 'project_enter':
            ehdsEnterProject((string) ($_POST['permit_id'] ?? ''));
            $redirectTo = $GLOBALS['BASEURL'] . "workspace/";
            break;

        case 'project_leave':
            ehdsLeaveProject('left by the user');
            ehdsFlash('info', "You are back in your own workspace.");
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
    $message = $e->getMessage();
    if (!($e instanceof UnexpectedValueException)) {
        // unexpected failure: keep the details in the server log and show the type
        error_log('EHDS ' . get_class($e) . ': ' . $message . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        $message = 'Unexpected error (' . get_class($e) . ($message !== '' ? ': ' . $message : '') . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ').';
    } elseif ($message === '') {
        $message = 'The operation failed.';
    }
    ehdsFlash('danger', $message);
}

$backView = ['dataset_decide' => 'datasets', 'permit_decide' => 'permits', 'permit_revoke' => 'active', 'release_decide' => 'releases'][$op] ?? null;
redirect($redirectTo ?? ($GLOBALS['BASEURL'] . "ehds/$back.php" . ($back === 'hdab' && $backView ? "?v=$backView" : '')));
