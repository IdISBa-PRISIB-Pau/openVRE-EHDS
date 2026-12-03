<?php

/**
 * EHDS secondary-use support (Regulation (EU) 2025/327).
 *
 *  - Data holders upload into an HDAB-controlled staging area (Art. 60, Art. 73(2)).
 *  - The HDAB approves datasets, and decides data permits (Art. 68).
 *  - Files of a permit-bound project can leave the environment only after the HDAB
 *    has reviewed a release request (Art. 73(2)); all actions are audited (Art. 73(1)(e)).
 */

use MongoDB\BSON\UTCDateTime;
use OpenVRE\Permission;

require_once __DIR__ . '/ehds_treatment.inc.php';

const EHDS_ROLE_HOLDER = 'ehds-data-holder';
const EHDS_ROLE_HDAB = 'ehds-hdab';
const EHDS_ROLE_USER = 'ehds-data-user';
const EHDS_MAX_PERMIT_YEARS = 10;      // Art. 68(12)
const EHDS_DEFAULT_RELEASE_DAYS = 14;  // validity of an approved release


/////////////////////////////////
/////// Basics
/////////////////////////////////

function ehdsRoot(): string
{
    return rtrim($GLOBALS['shared'], '/') . '/ehds';
}

function ehdsStagingRoot(): string
{
    return ehdsRoot() . '/staging';
}

function ehdsDatasetsRoot(): string
{
    return ehdsRoot() . '/datasets';
}

function ehdsUserDataRoot(): string
{
    return rtrim($GLOBALS['userDataDir'], '/');
}

function ehdsNewId(string $prefix): string
{
    return $prefix . bin2hex(random_bytes(8));
}

/**
 * HDAB menu entries the current user may use, with the number of items waiting in each.
 * Returns key => ['label', 'href', 'view', 'badge'].
 */
function ehdsHdabMenu(): array
{
    $items = [];
    if (ehdsCan(Permission::DecideDataset)) {
        $items['hdab_datasets'] = ['label' => 'Datasets to review', 'view' => 'datasets',
            'badge' => $GLOBALS['ehdsDatasetsCol']->countDocuments(['state' => 'staged'])];
    }
    if (ehdsCan(Permission::DecidePermit)) {
        $items['hdab_permits'] = ['label' => 'Permit applications', 'view' => 'permits',
            'badge' => $GLOBALS['ehdsPermitsCol']->countDocuments(['status' => 'requested'])];
        $items['hdab_active'] = ['label' => 'Active permits', 'view' => 'active', 'badge' => 0];
    }
    if (ehdsCan(Permission::ReviewOutput)) {
        $items['hdab_releases'] = ['label' => 'Result releases', 'view' => 'releases',
            'badge' => $GLOBALS['ehdsOutputsCol']->countDocuments(['status' => 'pending'])];
    }
    if (ehdsCan(Permission::ReviewOutput)) {
        $items['hdab_imports'] = ['label' => 'Imported files', 'view' => 'imports', 'badge' => 0];
    }
    if ($items) {
        $items['hdab_audit'] = ['label' => 'Audit log', 'view' => 'audit', 'badge' => 0];
    }
    foreach ($items as &$item) {
        $item['href'] = 'ehds/hdab.php?v=' . $item['view'];
    }

    return $items;
}

/**
 * File name safe to store and display. Unlike openVRE's cleanName(), it is UTF-8 aware, so accented letters
 * (Á, Í, É...) are kept intact instead of being cut into invalid bytes.
 */
function ehdsCleanName(string $name): string
{
    if (!mb_check_encoding($name, 'UTF-8')) {
        $name = mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
    }
    $clean = preg_replace('/[\(\) \/\\\\,#@><$%&!?¿¡*\'"{}:;º ª]/u', '-', $name);

    return $clean === null || $clean === '' ? 'file' : $clean;
}

function ehdsH($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ehdsDate($value): string
{
    if ($value instanceof UTCDateTime) {
        return $value->toDateTime()->format('Y-m-d H:i');
    }

    return $value ? (string) $value : '';
}

function ehdsCan(Permission $permission): bool
{
    if (empty($_SESSION['userId'])) {
        return false;
    }

    static $cache = [];
    try {
        $userId = $_SESSION['userId'];
        $cache[$userId] ??= getUserPermissions($userId);
        return in_array($permission->value, $cache[$userId], true);
    } catch (\Throwable $e) {
        return false;
    }
}

function ehdsRequire(Permission $permission): void
{
    if (!ehdsCan($permission)) {
        throw new UnexpectedValueException("Your role does not allow this operation ({$permission->value}).");
    }
}

function ehdsFlash(string $type, string $message): void
{
    $_SESSION['ehds_flash'][] = ['type' => $type, 'msg' => $message];
}

function ehdsCsrfToken(): string
{
    if (empty($_SESSION['ehds_csrf'])) {
        $_SESSION['ehds_csrf'] = bin2hex(random_bytes(16));
    }

    return $_SESSION['ehds_csrf'];
}

function ehdsCheckCsrf(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['ehds_csrf'] ?? '', $sent)) {
        throw new UnexpectedValueException("Invalid or missing form token. Reload the page and try again.");
    }
}

/**
 * Append-only audit trail. Fails closed: when the entry cannot be written, the caller's operation is aborted.
 */
function ehdsAudit(string $event, array $context = []): void
{
    $GLOBALS['ehdsAuditCol']->insertOne([
        'ts' => new UTCDateTime(),
        'event' => $event,
        'actor' => $_SESSION['userId'] ?? 'system',
        'actorInternalId' => $_SESSION['ehds_home_internal'] ?? ($_SESSION['internalUserId'] ?? null),
        'project' => ehdsContext()['projectCode'] ?? null,
        'role' => ehdsContext()['role'] ?? null,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        'context' => $context,
    ]);
}

function ehdsInlineViewAllowed(): bool
{
    return !empty($GLOBALS['EHDS_ALLOW_INLINE_VIEW']);
}


/////////////////////////////////
/////// Datasets (data holder / HDAB)
/////////////////////////////////

function ehdsGetDataset(string $id): ?array
{
    return $GLOBALS['ehdsDatasetsCol']->findOne(['_id' => $id]);
}

function ehdsListDatasets(array $filter = []): array
{
    return iterator_to_array($GLOBALS['ehdsDatasetsCol']->find($filter, ['sort' => ['createdAt' => -1]]), false);
}

function ehdsEnsureDir(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
        throw new UnexpectedValueException("Cannot create directory $path");
    }
}

/**
 * Data types and file formats registered in openVRE (the ones tool inputs are defined with).
 */
function ehdsListDataTypes(): array
{
    $ids = [];
    foreach ($GLOBALS['dataTypesCol']->find([], ['sort' => ['_id' => 1]]) as $row) {
        $ids[] = (string) $row['_id'];
    }

    return array_values(array_unique($ids));
}

function ehdsListFileFormats(): array
{
    $ids = [];
    foreach ($GLOBALS['fileFormatsCol']->find([], ['sort' => ['_id' => 1]]) as $row) {
        $ids[] = (string) $row['_id'];
    }

    return array_values(array_unique($ids));
}

/**
 * Data holder uploads one or more files into staging. Creates the dataset on first call,
 * appends to it when $input['dataset_id'] is given.
 */
function ehdsHolderUpload(array $input, array $files): array
{
    ehdsRequire(Permission::UploadDataset);

    $holderId = $_SESSION['userId'];
    $datasetId = trim((string) ($input['dataset_id'] ?? ''));

    if ($datasetId !== '') {
        $dataset = $GLOBALS['ehdsDatasetsCol']->findOne(['_id' => $datasetId, 'holderUserId' => $holderId]);
        if (!$dataset || !in_array($dataset['state'], ['staged', 'returned'], true)) {
            throw new UnexpectedValueException("Dataset not found or no longer open for uploads.");
        }
    } else {
        $title = sanitizeString($input['title'] ?? '');
        if ($title === '') {
            throw new UnexpectedValueException("A dataset title is required.");
        }

        $dataType = sanitizeString($input['data_type'] ?? '');
        if (!in_array($dataType, ehdsListDataTypes(), true)) {
            throw new UnexpectedValueException("Select the data type of the dataset.");
        }
        $format = sanitizeString($input['format'] ?? '');
        if ($format !== '' && !in_array($format, ehdsListFileFormats(), true)) {
            throw new UnexpectedValueException("Unknown file format '$format'.");
        }

        $user = getUserById($holderId);
        $dataset = [
            '_id' => ehdsNewId('DS'),
            'title' => $title,
            'description' => sanitizeString($input['description'] ?? ''),
            'holderOrg' => sanitizeString($input['holder_org'] ?? '') ?: $user->getInstitution(),
            'holderUserId' => $holderId,
            'dataType' => $dataType,
            'format' => $format,
            'state' => 'staged',
            'files' => [],
            'createdAt' => new UTCDateTime(),
        ];
        $GLOBALS['ehdsDatasetsCol']->insertOne($dataset);
        ehdsAudit('dataset.created', ['datasetId' => $dataset['_id'], 'title' => $title]);
    }

    $uploads = ehdsNormaliseUploads($files['files'] ?? null);
    if (!$uploads) {
        throw new UnexpectedValueException("Select at least one file to upload.");
    }

    $dir = ehdsStagingRoot() . '/' . $dataset['_id'];
    ehdsEnsureDir($dir);
    $known = array_column((array) $dataset['files'], 'name');

    $added = [];
    foreach ($uploads as $upload) {
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            throw new UnexpectedValueException("Upload error (code {$upload['error']}) for '{$upload['name']}'.");
        }
        if ($upload['size'] <= 0) {
            throw new UnexpectedValueException("File '{$upload['name']}' is empty.");
        }

        $name = ehdsCleanName(basename($upload['name']));
        if ($name === '' || $name[0] === '.' || in_array($name, $known, true) || file_exists("$dir/$name")) {
            throw new UnexpectedValueException("Invalid or duplicated file name '$name'.");
        }
        if (!ehdsMoveUploadedFile($upload['tmp_name'], "$dir/$name")) {
            throw new UnexpectedValueException("Could not store '$name'.");
        }

        chmod("$dir/$name", 0640);
        $added[] = ['name' => $name, 'size' => filesize("$dir/$name"), 'sha256' => hash_file('sha256', "$dir/$name")];
        $known[] = $name;
    }

    $GLOBALS['ehdsDatasetsCol']->updateOne(
        ['_id' => $dataset['_id']],
        ['$push' => ['files' => ['$each' => $added]], '$set' => ['updatedAt' => new UTCDateTime()]]
    );
    ehdsAudit('dataset.files_uploaded', ['datasetId' => $dataset['_id'], 'files' => array_column($added, 'name')]);

    return ehdsGetDataset($dataset['_id']);
}

/** Thin wrappers so the logic can be tested from the command line (EHDS_TESTING is defined only by the tests). */
function ehdsIsUploadedFile(string $path): bool
{
    return defined('EHDS_TESTING') ? is_file($path) : is_uploaded_file($path);
}

function ehdsMoveUploadedFile(string $from, string $to): bool
{
    return defined('EHDS_TESTING') ? rename($from, $to) : move_uploaded_file($from, $to);
}

function ehdsNormaliseUploads($filesEntry): array
{
    if (!is_array($filesEntry) || !isset($filesEntry['name'])) {
        return [];
    }

    // A single <input type="file" name="x"> gives scalars; name="x[]" gives arrays. Normalise to arrays.
    if (!is_array($filesEntry['name'])) {
        foreach (['name', 'tmp_name', 'error', 'size'] as $field) {
            $filesEntry[$field] = [$filesEntry[$field] ?? null];
        }
    }

    $out = [];
    $names = (array) $filesEntry['name'];
    foreach ($names as $i => $name) {
        if (($filesEntry['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = [
            'name' => (string) $name,
            'tmp_name' => $filesEntry['tmp_name'][$i],
            'error' => $filesEntry['error'][$i],
            'size' => (int) $filesEntry['size'][$i],
        ];
    }

    return $out;
}

/**
 * HDAB decision on a staged dataset: approve (moved out of staging, made read-only) or reject.
 */
function ehdsDecideDataset(string $id, string $decision, string $note, string $preparation = '', array $input = []): void
{
    ehdsRequire(Permission::DecideDataset);

    $dataset = ehdsGetDataset($id);
    if (!$dataset || $dataset['state'] !== 'staged') {
        throw new UnexpectedValueException("Dataset not found or not awaiting a decision.");
    }

    $set = ['decidedBy' => $_SESSION['userId'], 'decidedAt' => new UTCDateTime(), 'decisionNote' => $note];
    if ($decision === 'approve') {
        if (trim($preparation) === '' || empty($dataset['files'])) {
            throw new UnexpectedValueException("Approval needs at least one file and a statement of how the data was prepared (pseudonymised/anonymised).");
        }
        ehdsRequireClassified($dataset);

        ehdsEnsureDir(ehdsDatasetsRoot());
        $from = ehdsStagingRoot() . '/' . $id;
        $to = ehdsDatasetsRoot() . '/' . $id;
        if (!is_dir($from) || file_exists($to) || !rename($from, $to)) {
            throw new UnexpectedValueException("Could not move the dataset out of staging.");
        }
        foreach ($dataset['files'] as $file) {
            chmod("$to/{$file['name']}", 0444);
        }
        chmod($to, 0555);

        $set['state'] = 'available';
        $set['preparation'] = trim($preparation);
    } elseif ($decision === 'return') {
        if (trim($note) === '') {
            throw new UnexpectedValueException("Explain to the holder what has to change.");
        }
        $set['state'] = 'returned';
        $set['returnedAt'] = new UTCDateTime();
        $set['requiredTreatments'] = ehdsParseTreatmentInput($dataset, $input);
    } elseif ($decision === 'reject') {
        if (trim($note) === '') {
            throw new UnexpectedValueException("A justification is required to reject a dataset.");
        }
        $set['state'] = 'rejected';
    } else {
        throw new UnexpectedValueException("Unknown decision.");
    }

    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => $id], ['$set' => $set]);
    ehdsAudit('dataset.' . $decision, ['datasetId' => $id, 'note' => $note]);
}

/////////////////////////////////
/////// Variable classification and treatment
/////////////////////////////////

/** Secret used to pseudonymise one dataset: derived from an HDAB master key that never leaves the server. */
function ehdsPseudonymKey(string $datasetId): string
{
    $dir = ehdsRoot() . '/keys';
    $file = "$dir/master.key";
    if (!is_file($file)) {
        ehdsEnsureDir($dir);
        chmod($dir, 0700);
        file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
        chmod($file, 0600);
    }

    return hash_hmac('sha256', $datasetId, trim((string) file_get_contents($file)));
}

/** [file name => [columns]] for the tabular files of a dataset still in staging. */
function ehdsDatasetTables(array $dataset): array
{
    $tables = [];
    foreach ((array) ($dataset['files'] ?? []) as $file) {
        if (!ehdsIsTabularName($file['name'])) {
            continue;
        }
        $path = ehdsStagingRoot() . '/' . $dataset['_id'] . '/' . $file['name'];
        if (is_file($path)) {
            $tables[$file['name']] = ehdsTableColumns($path);
        }
    }

    return $tables;
}

/** Variables of a dataset as [file => [column => ['class' => ..., 'note' => ...]]]. */
function ehdsVariableMap(array $dataset): array
{
    $map = [];
    foreach ((array) ($dataset['variables'] ?? []) as $v) {
        $map[$v['file']][$v['column']] = ['class' => $v['class'], 'note' => $v['note'] ?? ''];
    }

    return $map;
}

/** Columns of tabular files that have no classification yet: list of "file: column". */
function ehdsUnclassified(array $dataset): array
{
    $map = ehdsVariableMap($dataset);
    $missing = [];
    foreach (ehdsDatasetTables($dataset) as $file => $columns) {
        foreach ($columns as $column) {
            if (empty($map[$file][$column]['class'])) {
                $missing[] = "$file: $column";
            }
        }
    }

    return $missing;
}

function ehdsRequireClassified(array $dataset): void
{
    $missing = ehdsUnclassified($dataset);
    if ($missing) {
        throw new UnexpectedValueException("The holder has not classified all variables yet (" . count($missing) . " missing, e.g. " . $missing[0] . ").");
    }
}

/** Holder classifies every column of the tabular files of one of their datasets. */
function ehdsClassifyDataset(string $id, array $input): void
{
    ehdsRequire(Permission::UploadDataset);

    $dataset = $GLOBALS['ehdsDatasetsCol']->findOne(['_id' => $id, 'holderUserId' => $_SESSION['userId']]);
    if (!$dataset || !in_array($dataset['state'], ['staged', 'returned'], true)) {
        throw new UnexpectedValueException("Dataset not found or no longer open for changes.");
    }

    $variables = [];
    foreach (ehdsDatasetTables($dataset) as $file => $columns) {
        foreach ($columns as $column) {
            $class = (string) ($input['class'][$file][$column] ?? '');
            if (!isset(EHDS_VAR_CLASSES[$class])) {
                throw new UnexpectedValueException("Choose a class for '$column' in $file.");
            }
            $variables[] = [
                'file' => $file,
                'column' => $column,
                'class' => $class,
                'note' => sanitizeString($input['note'][$file][$column] ?? ''),
            ];
        }
    }
    if (!$variables) {
        throw new UnexpectedValueException("This dataset has no tabular (CSV/TSV) files to classify.");
    }

    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => $id], ['$set' => ['variables' => $variables, 'classifiedAt' => new UTCDateTime()]]);
    $counts = array_count_values(array_column($variables, 'class'));
    ehdsAudit('dataset.classified', ['datasetId' => $id, 'counts' => $counts]);
}

/** Holder removes one file from a dataset that is still open (staged or returned), e.g. to upload a treated replacement. */
function ehdsRemoveDatasetFile(string $id, string $name): void
{
    ehdsRequire(Permission::UploadDataset);

    $dataset = $GLOBALS['ehdsDatasetsCol']->findOne(['_id' => $id, 'holderUserId' => $_SESSION['userId']]);
    if (!$dataset || !in_array($dataset['state'], ['staged', 'returned'], true)) {
        throw new UnexpectedValueException("Dataset not found or no longer open for changes.");
    }

    $files = array_values(array_filter((array) $dataset['files'], fn($f) => $f['name'] !== $name));
    if (count($files) === count((array) $dataset['files'])) {
        throw new UnexpectedValueException("File not found in this dataset.");
    }
    $path = ehdsStagingRoot() . '/' . $id . '/' . basename($name);
    if (is_file($path) && !unlink($path)) {
        throw new UnexpectedValueException("Could not remove the file.");
    }

    $variables = array_values(array_filter((array) ($dataset['variables'] ?? []), fn($v) => $v['file'] !== $name));
    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => $id], ['$set' => ['files' => $files, 'variables' => $variables, 'updatedAt' => new UTCDateTime()]]);
    ehdsAudit('dataset.file_removed', ['datasetId' => $id, 'file' => $name]);
}

function ehdsResubmitDataset(string $id): void
{
    ehdsRequire(Permission::UploadDataset);

    $dataset = $GLOBALS['ehdsDatasetsCol']->findOne(['_id' => $id, 'holderUserId' => $_SESSION['userId'], 'state' => 'returned']);
    if (!$dataset) {
        throw new UnexpectedValueException("Dataset not found or not returned by the HDAB.");
    }
    if (empty($dataset['files'])) {
        throw new UnexpectedValueException("Upload the revised files first.");
    }
    ehdsRequireClassified($dataset);

    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => $id], ['$set' => ['state' => 'staged', 'resubmittedAt' => new UTCDateTime()]]);
    ehdsAudit('dataset.resubmitted', ['datasetId' => $id]);
}

/**
 * Reads the HDAB's treatment form: treat[file][column] = method, param[file][column] = parameter.
 * Returns [file => [column => ['method', 'param']]] without the "none" entries.
 */
function ehdsParseTreatmentInput(array $dataset, array $input): array
{
    $spec = [];
    $tables = ehdsDatasetTables($dataset);
    foreach ((array) ($input['treat'] ?? []) as $file => $columns) {
        if (!isset($tables[$file]) || !is_array($columns)) {
            throw new UnexpectedValueException("Unknown file '$file'.");
        }
        foreach ($columns as $column => $method) {
            if (!in_array($column, $tables[$file], true)) {
                throw new UnexpectedValueException("Unknown column '$column' in $file.");
            }
            if ($method === '' || $method === 'none') {
                continue;
            }
            $spec[$file][$column] = ehdsNormaliseTreatment($column, (string) $method, $input['param'][$file][$column] ?? '');
        }
    }

    return $spec;
}

/**
 * HDAB treats the dataset itself (Art. 57(1)(b), Art. 66): preview only, or apply and publish.
 * The original files stay in a restricted folder; researchers only ever see the treated copy.
 * Returns the per-file reports.
 */
function ehdsTreatDataset(string $id, array $input, bool $apply, string $note = ''): array
{
    ehdsRequire(Permission::DecideDataset);

    $dataset = ehdsGetDataset($id);
    if (!$dataset || $dataset['state'] !== 'staged') {
        throw new UnexpectedValueException("Dataset not found or not awaiting a decision.");
    }
    ehdsRequireClassified($dataset);

    $spec = ehdsParseTreatmentInput($dataset, $input);
    $varMap = ehdsVariableMap($dataset);
    $tables = ehdsDatasetTables($dataset);

    // Direct identifiers cannot stay as they are in data made available for secondary use
    $left = [];
    foreach ($tables as $file => $columns) {
        foreach ($columns as $column) {
            $method = $spec[$file][$column]['method'] ?? 'none';
            if (($varMap[$file][$column]['class'] ?? '') === 'direct_identifier' && !in_array($method, ['drop', 'pseudonymise'], true)) {
                $left[] = "$file: $column";
            }
        }
    }
    if ($left) {
        throw new UnexpectedValueException("Direct identifiers must be removed or pseudonymised (" . implode(', ', $left) . ").");
    }

    $key = ehdsPseudonymKey($id);
    $from = ehdsStagingRoot() . '/' . $id;
    $to = ehdsDatasetsRoot() . '/' . $id;

    if ($apply) {
        ehdsEnsureDir(ehdsDatasetsRoot());
        if (file_exists($to)) {
            throw new UnexpectedValueException("A published copy of this dataset already exists.");
        }
        ehdsEnsureDir($to);
    }

    $reports = [];
    $newFiles = [];
    try {
        foreach ((array) $dataset['files'] as $file) {
            $name = $file['name'];
            $in = "$from/$name";
            if (!is_file($in)) {
                throw new UnexpectedValueException("File $name is missing from staging.");
            }

            if (isset($tables[$name])) {
                $qi = array_keys(array_filter($varMap[$name] ?? [], fn($v) => $v['class'] === 'quasi_identifier'));
                $fileSpec = $spec[$name] ?? [];
                $reports[$name] = ehdsApplyTreatments($in, $apply ? "$to/$name" : null, $fileSpec, $key, $qi);
            } elseif ($apply && !copy($in, "$to/$name")) {
                throw new UnexpectedValueException("Could not copy $name.");
            }

            if ($apply) {
                $newFiles[] = ['name' => $name, 'size' => filesize("$to/$name"), 'sha256' => hash_file('sha256', "$to/$name")];
            }
        }
    } catch (\Throwable $e) {
        if ($apply) {
            foreach (glob("$to/*") ?: [] as $partial) {
                @unlink($partial);
            }
            @rmdir($to);
        }
        throw $e;
    }

    if (!$apply) {
        return $reports;
    }

    // Keep the originals, restricted, for provenance; they are never served to anybody
    $originals = ehdsRoot() . '/originals';
    ehdsEnsureDir($originals);
    chmod($originals, 0700);
    if (!rename($from, "$originals/$id")) {
        throw new UnexpectedValueException("Could not archive the original files.");
    }
    foreach ($newFiles as $f) {
        chmod("$to/{$f['name']}", 0444);
    }
    chmod($to, 0555);

    $described = [];
    foreach ($spec as $file => $columns) {
        $described[] = "$file: " . ehdsDescribeTreatments($columns);
    }
    $preparation = 'Treated by the HDAB. ' . ($described ? implode(' | ', $described) : 'No column changes.');

    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => $id], ['$set' => [
        'state' => 'available',
        'originalFiles' => (array) $dataset['files'],
        'files' => $newFiles,
        'preparation' => $preparation,
        'treatment' => ['by' => $_SESSION['userId'], 'at' => new UTCDateTime(), 'spec' => $spec, 'reports' => $reports],
        'decidedBy' => $_SESSION['userId'],
        'decidedAt' => new UTCDateTime(),
        'decisionNote' => $note,
    ]]);
    ehdsAudit('dataset.treated', [
        'datasetId' => $id,
        'spec' => $spec,
        'reports' => $reports,
        'inputSha256' => array_column((array) $dataset['files'], 'sha256', 'name'),
        'outputSha256' => array_column($newFiles, 'sha256', 'name'),
    ]);

    return $reports;
}

/** Short text for researchers: what the dataset contains and how it was prepared. */
function ehdsDatasetSummary(array $dataset): string
{
    $parts = [];
    $counts = array_count_values(array_column((array) ($dataset['variables'] ?? []), 'class'));
    if ($counts) {
        $labels = ['direct_identifier' => 'direct identifiers', 'quasi_identifier' => 'quasi-identifiers', 'special_category' => 'special-category variables', 'other_personal' => 'other personal variables', 'non_personal' => 'non-personal variables'];
        $items = [];
        foreach ($labels as $key => $label) {
            if (!empty($counts[$key])) {
                $items[] = $counts[$key] . ' ' . $label;
            }
        }
        $parts[] = 'Variables as classified by the holder: ' . implode(', ', $items) . '.';
    }
    if (!empty($dataset['preparation'])) {
        $parts[] = 'Preparation: ' . $dataset['preparation'];
    }

    return implode(' ', $parts);
}

function ehdsWithdrawDataset(string $id): void
{
    $dataset = ehdsGetDataset($id);
    if (!$dataset) {
        throw new UnexpectedValueException("Dataset not found.");
    }
    if (!ehdsCan(Permission::DecideDataset) && $dataset['holderUserId'] !== ($_SESSION['userId'] ?? null)) {
        throw new UnexpectedValueException("Only the holder or the HDAB can withdraw a dataset.");
    }

    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => $id], ['$set' => ['state' => 'withdrawn', 'withdrawnAt' => new UTCDateTime()]]);
    ehdsAudit('dataset.withdrawn', ['datasetId' => $id]);
}


/////////////////////////////////
/////// Permits (researcher / HDAB)
/////////////////////////////////

function ehdsGetPermit(string $id): ?array
{
    return $GLOBALS['ehdsPermitsCol']->findOne(['_id' => $id]);
}

function ehdsListPermits(array $filter = []): array
{
    return iterator_to_array($GLOBALS['ehdsPermitsCol']->find($filter, ['sort' => ['createdAt' => -1]]), false);
}

function ehdsPermitIsActive(array $permit): bool
{
    if (($permit['status'] ?? '') !== 'approved') {
        return false;
    }

    $now = time();
    $from = isset($permit['validFrom']) ? $permit['validFrom']->toDateTime()->getTimestamp() : PHP_INT_MAX;
    $to = isset($permit['validTo']) ? $permit['validTo']->toDateTime()->getTimestamp() : 0;

    return $from <= $now && $now <= $to;
}

function ehdsActivePermit(string $projectCode, string $ownerInternalId): ?array
{
    $permits = $GLOBALS['ehdsPermitsCol']->find(['projectCode' => $projectCode, 'ownerInternalId' => $ownerInternalId, 'status' => 'approved']);
    foreach ($permits as $permit) {
        if (ehdsPermitIsActive($permit)) {
            return $permit;
        }
    }

    return null;
}

/**
 * A project is EHDS-controlled once a permit for it was approved (and stays so after expiry or revocation).
 */
function ehdsIsControlledProject(?string $projectCode, ?string $ownerInternalId): bool
{
    if (!$projectCode || !$ownerInternalId) {
        return false;
    }

    return $GLOBALS['ehdsPermitsCol']->countDocuments([
        'projectCode' => $projectCode,
        'ownerInternalId' => $ownerInternalId,
        'status' => ['$in' => ['approved', 'expired', 'revoked']],
    ]) > 0;
}

const EHDS_APPLICATION_DOC_KINDS = [
    'protocol' => 'Research protocol',
    'ethics' => 'Ethics committee approval',
];
const EHDS_APPLICATION_DOC_EXT = ['pdf', 'doc', 'docx', 'odt', 'txt'];
const EHDS_APPLICATION_DOC_MAX = 20 * 1024 * 1024;

/**
 * Validates the supporting documents of an access application (one file per kind, all required).
 * Returns [kind => upload]. Throws before anything is stored.
 */
function ehdsValidateApplicationDocs(array $files, bool $ethicsWaived = false): array
{
    $out = [];
    foreach (EHDS_APPLICATION_DOC_KINDS as $kind => $label) {
        if ($kind === 'ethics' && $ethicsWaived) {
            continue;
        }
        $uploads = ehdsNormaliseUploads($files[$kind] ?? null);
        if (count($uploads) !== 1) {
            throw new UnexpectedValueException("Attach exactly one file for: $label.");
        }
        $upload = $uploads[0];
        if ($upload['error'] !== UPLOAD_ERR_OK || !ehdsIsUploadedFile($upload['tmp_name'])) {
            throw new UnexpectedValueException("Upload failed for: $label (code {$upload['error']}).");
        }
        if ($upload['size'] <= 0 || $upload['size'] > EHDS_APPLICATION_DOC_MAX) {
            throw new UnexpectedValueException("$label must be between 1 byte and " . (EHDS_APPLICATION_DOC_MAX / 1048576) . " MB.");
        }
        $ext = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, EHDS_APPLICATION_DOC_EXT, true)) {
            throw new UnexpectedValueException("$label: allowed file types are " . implode(', ', EHDS_APPLICATION_DOC_EXT) . ".");
        }
        $out[$kind] = $upload + ['ext' => $ext];
    }

    return $out;
}

function ehdsRequestPermit(array $input, array $files = []): string
{
    ehdsRequire(Permission::RequestPermit);

    // New applications create their own shared research project when the permit is approved.
    // (An application naming one of the researcher's existing projects keeps the previous single-owner behaviour.)
    $shared = (string) ($input['project_id'] ?? '') === '';
    if ($shared) {
        $projectName = sanitizeString($input['project_name'] ?? '');
        if ($projectName === '') {
            throw new UnexpectedValueException("Give the research project a name.");
        }
        $projectCode = createLabel_proj();
    } else {
        $projects = getProjects_byOwner();
        $project = $projects[$input['project_id']] ?? null;
        if (!$project) {
            throw new UnexpectedValueException("Select one of your projects.");
        }
        $projectCode = basename($project['path']);
        $projectName = $project['name'] ?? $projectCode;
    }

    $datasetIds = array_values(array_unique(array_filter((array) ($input['dataset_ids'] ?? []), 'is_string')));
    if (!$datasetIds) {
        throw new UnexpectedValueException("Select at least one dataset.");
    }
    foreach ($datasetIds as $datasetId) {
        $dataset = ehdsGetDataset($datasetId);
        if (!$dataset || $dataset['state'] !== 'available') {
            throw new UnexpectedValueException("Dataset $datasetId is not available.");
        }
    }

    $purpose = sanitizeString($input['purpose'] ?? '');
    if ($purpose === '') {
        throw new UnexpectedValueException("A detailed purpose is required (Art. 68(10)(b)).");
    }

    // Art. 67(2)(j): the ethics assessment is only needed where national law requires it
    $ethicsWaiver = '';
    if (!empty($input['ethics_not_required'])) {
        $ethicsWaiver = sanitizeString($input['ethics_reason'] ?? '');
        if ($ethicsWaiver === '') {
            throw new UnexpectedValueException("Explain why no ethics assessment is required, or attach the ethics committee approval.");
        }
    }
    $docUploads = ehdsValidateApplicationDocs($files, $ethicsWaiver !== '');

    if (!$shared) {
        $open = $GLOBALS['ehdsPermitsCol']->countDocuments([
            'projectCode' => $projectCode,
            'ownerInternalId' => $_SESSION['internalUserId'],
            'status' => ['$in' => ['requested', 'approved']],
        ]);
        if ($open > 0) {
            throw new UnexpectedValueException("This project already has a pending or active permit.");
        }
    }

    $team = [$_SESSION['userId']];
    foreach (preg_split('/[\s,;]+/', (string) ($input['team'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $email) {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && !in_array($email, $team, true)) {
            $team[] = $email;
        }
    }

    $permitId = ehdsNewId('PERMIT');
    $docDir = ehdsRoot() . '/applications/' . $permitId;
    ehdsEnsureDir($docDir);
    $documents = [];
    foreach ($docUploads as $kind => $upload) {
        $stored = $kind . '.' . $upload['ext'];
        if (!ehdsMoveUploadedFile($upload['tmp_name'], "$docDir/$stored")) {
            throw new UnexpectedValueException("Could not store " . EHDS_APPLICATION_DOC_KINDS[$kind] . ".");
        }
        chmod("$docDir/$stored", 0640);
        $documents[] = [
            'kind' => $kind,
            'label' => EHDS_APPLICATION_DOC_KINDS[$kind],
            'name' => ehdsCleanName(basename($upload['name'])),
            'stored' => $stored,
            'size' => filesize("$docDir/$stored"),
            'sha256' => hash_file('sha256', "$docDir/$stored"),
        ];
    }

    $projectOwnerId = $shared ? ehdsNewId('EHDSPRJ') : null;
    $permit = [
        '_id' => $permitId,
        'projectId' => $shared ? null : $input['project_id'],
        'projectCode' => $projectCode,
        'projectName' => $projectName,
        'projectDescription' => $shared ? sanitizeString($input['project_description'] ?? '') : null,
        'projectOwnerId' => $projectOwnerId,
        'ownerInternalId' => $shared ? $projectOwnerId : $_SESSION['internalUserId'],
        'principalInvestigator' => $_SESSION['userId'],
        'authorisedUsers' => $team,
        'datasetIds' => $datasetIds,
        'purpose' => $purpose,
        'documents' => $documents,
        'ethicsNotRequired' => $ethicsWaiver !== '' ? $ethicsWaiver : null,
        'requestedUntil' => sanitizeString($input['requested_until'] ?? ''),
        'status' => 'requested',
        'allowedTools' => [],
        'createdAt' => new UTCDateTime(),
    ];
    $GLOBALS['ehdsPermitsCol']->insertOne($permit);
    ehdsAudit('permit.requested', ['permitId' => $permit['_id'], 'projectCode' => $projectCode, 'datasetIds' => $datasetIds, 'documents' => array_column($documents, 'sha256', 'kind')]);

    return $permit['_id'];
}

/**
 * Active tools the HDAB can allow in a permit: [['id', 'name', 'interactive'], ...].
 */
function ehdsListTools(): array
{
    $out = [];
    foreach ($GLOBALS['toolsCol']->find(['status' => 1], ['sort' => ['name' => 1]]) as $tool) {
        $out[] = [
            'id' => (string) $tool['_id'],
            'name' => (string) ($tool['name'] ?? $tool['_id']),
            'interactive' => !empty($tool['infrastructure']['interactive']),
        ];
    }

    return $out;
}

function ehdsDecidePermit(string $id, string $decision, array $input): void
{
    ehdsRequire(Permission::DecidePermit);

    $permit = ehdsGetPermit($id);
    if (!$permit || $permit['status'] !== 'requested') {
        throw new UnexpectedValueException("Permit not found or not awaiting a decision.");
    }

    $set = ['decidedBy' => $_SESSION['userId'], 'decidedAt' => new UTCDateTime(), 'justification' => sanitizeString($input['justification'] ?? '')];

    if ($decision === 'approve') {
        $now = new DateTimeImmutable();
        $max = $now->modify('+' . EHDS_MAX_PERMIT_YEARS . ' years');
        $validTo = !empty($input['valid_to']) ? DateTimeImmutable::createFromFormat('!Y-m-d', (string) $input['valid_to']) : $now->modify('+1 year');
        if (!$validTo || $validTo <= $now || $validTo > $max) {
            throw new UnexpectedValueException("The end date must be in the future and at most " . EHDS_MAX_PERMIT_YEARS . " years ahead (Art. 68(12)).");
        }

        $requestedTools = is_array($input['allowed_tools'] ?? null)
            ? $input['allowed_tools']
            : preg_split('/[\s,;]+/', (string) ($input['allowed_tools'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $known = array_column(ehdsListTools(), 'id');
        $tools = [];
        foreach ($requestedTools as $toolId) {
            $toolId = trim((string) $toolId);
            if ($toolId === '') {
                continue;
            }
            if (!in_array($toolId, $known, true)) {
                throw new UnexpectedValueException("Unknown or inactive tool '$toolId'.");
            }
            $tools[] = $toolId;
        }
        $tools = array_values(array_unique($tools));
        $set += [
            'status' => 'approved',
            'validFrom' => new UTCDateTime(),
            'validTo' => new UTCDateTime($validTo->getTimestamp() * 1000),
            'allowedTools' => $tools,
            'conditions' => sanitizeString($input['conditions'] ?? ''),
        ];
    } elseif ($decision === 'reject') {
        if ($set['justification'] === '') {
            throw new UnexpectedValueException("A justification is required to refuse a permit (Art. 68(9)).");
        }
        $set['status'] = 'rejected';
    } else {
        throw new UnexpectedValueException("Unknown decision.");
    }

    if ($decision === 'approve' && ehdsIsSharedPermit($permit) && empty($permit['projectDirId'])) {
        $set['projectDirId'] = ehdsProvisionProject($permit);
    }

    $GLOBALS['ehdsPermitsCol']->updateOne(['_id' => $id], ['$set' => $set]);
    ehdsAudit('permit.' . $decision, ['permitId' => $id, 'projectCode' => $permit['projectCode'], 'validTo' => $input['valid_to'] ?? null]);
}

function ehdsRevokePermit(string $id, string $reason): void
{
    ehdsRequire(Permission::DecidePermit);

    $permit = ehdsGetPermit($id);
    if (!$permit || $permit['status'] !== 'approved') {
        throw new UnexpectedValueException("Only approved permits can be revoked.");
    }
    if (trim($reason) === '') {
        throw new UnexpectedValueException("A reason is required.");
    }

    $GLOBALS['ehdsPermitsCol']->updateOne(['_id' => $id], ['$set' => ['status' => 'revoked', 'revokedAt' => new UTCDateTime(), 'revokedBy' => $_SESSION['userId'], 'revokeReason' => $reason]]);
    ehdsTeardownPermit($permit, 'revoked');
    ehdsAudit('permit.revoked', ['permitId' => $id, 'reason' => $reason]);
}

/**
 * Remove the dataset links from the researcher's project and void pending releases.
 */
function ehdsTeardownPermit(array $permit, string $why): int
{
    $removed = 0;
    $ids = array_column(iterator_to_array($GLOBALS['filesMetaCol']->find(['ehds_permit' => $permit['_id']], ['projection' => ['_id' => 1]]), false), '_id');
    foreach ($ids as $fileId) {
        $file = $GLOBALS['filesCol']->findOne(['_id' => $fileId]);
        if ($file) {
            $path = ehdsUserDataRoot() . '/' . $file['path'];
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
            try {
                deleteGSFileBNS($fileId, 1);
            } catch (\Throwable $e) {
                // registry entry already gone
            }
        }
        $removed++;
    }

    $GLOBALS['ehdsOutputsCol']->updateMany(
        ['permitId' => $permit['_id'], 'status' => ['$in' => ['pending', 'approved']]],
        ['$set' => ['status' => 'void', 'voidReason' => $why]]
    );

    return $removed;
}

/**
 * Cron entry point (scripts/ehds_expire.php): expire permits past their end date.
 */
function ehdsExpirePermits(): int
{
    $count = 0;
    $due = $GLOBALS['ehdsPermitsCol']->find(['status' => 'approved', 'validTo' => ['$lt' => new UTCDateTime()]]);
    foreach ($due as $permit) {
        $GLOBALS['ehdsPermitsCol']->updateOne(['_id' => $permit['_id']], ['$set' => ['status' => 'expired', 'expiredAt' => new UTCDateTime()]]);
        $removed = ehdsTeardownPermit($permit, 'expired');
        ehdsAudit('permit.expired', ['permitId' => $permit['_id'], 'linksRemoved' => $removed]);
        $count++;
    }

    return $count;
}

/**
 * Researcher side: make the datasets of an approved permit visible in the project as read-only
 * hard links (no copy, revocable). Safe to call repeatedly.
 */
function ehdsAttachPermit(string $permitId): int
{
    ehdsRequire(Permission::RequestPermit);

    $permit = ehdsGetPermit($permitId);
    if (!$permit || $permit['ownerInternalId'] !== $_SESSION['internalUserId'] || !in_array($_SESSION['userId'], $permit['authorisedUsers'], true)) {
        throw new UnexpectedValueException("Permit not found.");
    }
    if (ehdsIsSharedPermit($permit) && ehdsMemberRole($permit, $_SESSION['userId']) !== EHDS_ROLE_PI) {
        throw new UnexpectedValueException("Only the principal investigator can open the datasets in the project.");
    }
    if (!ehdsPermitIsActive($permit)) {
        throw new UnexpectedValueException("This permit is not active.");
    }

    $internalId = $_SESSION['internalUserId'];
    $code = $permit['projectCode'];
    $projectRel = "$internalId/$code";
    if (is_null(getGSFileId_fromPath($projectRel)) || !is_dir(ehdsUserDataRoot() . "/$projectRel")) {
        throw new UnexpectedValueException("The project of this permit no longer exists.");
    }

    $rootRel = "$projectRel/ehds";
    ehdsEnsureWorkspaceDir($code, $rootRel);

    $linked = 0;
    foreach ($permit['datasetIds'] as $datasetId) {
        $dataset = ehdsGetDataset($datasetId);
        if (!$dataset || $dataset['state'] !== 'available') {
            ehdsFlash('warning', "Dataset $datasetId is no longer available and was skipped.");
            continue;
        }

        $dirRel = "$rootRel/$datasetId";
        ehdsEnsureWorkspaceDir($code, $dirRel);

        foreach ($dataset['files'] as $file) {
            $src = ehdsDatasetsRoot() . "/$datasetId/{$file['name']}";
            $dstRel = "$dirRel/{$file['name']}";
            $dst = ehdsUserDataRoot() . "/$dstRel";
            if (!is_file($src)) {
                throw new UnexpectedValueException("Dataset file {$file['name']} is missing on the server.");
            }
            if (!file_exists($dst) && !@link($src, $dst)) {
                throw new UnexpectedValueException("Cannot link dataset files into the project (data and workspace must share one filesystem).");
            }

            uploadGSFileBNS(
                $code,
                $dstRel,
                $dst,
                [
                    'owner' => $internalId,
                    'size' => filesize($dst),
                    'mtime' => new UTCDateTime(filemtime($dst) * 1000),
                    'expiration' => $permit['validTo'],
                ],
                [
                    'ehds_dataset' => $datasetId,
                    'ehds_permit' => $permitId,
                    'data_type' => $dataset['dataType'] ?? '',
                    'format' => $dataset['format'] ?? '',
                    'description' => $dataset['title'],
                    'validated' => true,
                    'visible' => true,
                ]
            );
            $linked++;
        }
    }

    $GLOBALS['ehdsPermitsCol']->updateOne(['_id' => $permitId], ['$set' => ['attachedAt' => new UTCDateTime()]]);
    ehdsAudit('permit.attached', ['permitId' => $permitId, 'files' => $linked]);

    return $linked;
}

function ehdsEnsureWorkspaceDir(string $projectCode, string $rel): void
{
    $abs = ehdsUserDataRoot() . "/$rel";
    if (!is_dir($abs) && !mkdir($abs, 0775, true) && !is_dir($abs)) {
        throw new UnexpectedValueException("Cannot create $rel");
    }
    createGSDirBNS($projectCode, $rel, 1);
}


/////////////////////////////////
/////// Output release (researcher / HDAB)
/////////////////////////////////

function ehdsGetRelease(string $id): ?array
{
    return $GLOBALS['ehdsOutputsCol']->findOne(['_id' => $id]);
}

function ehdsListReleases(array $filter = []): array
{
    return iterator_to_array($GLOBALS['ehdsOutputsCol']->find($filter, ['sort' => ['createdAt' => -1]]), false);
}

function ehdsRequestRelease(array $fileIds, string $justification): string
{
    ehdsRequire(Permission::RequestRelease);

    $fileIds = array_values(array_unique(array_filter($fileIds, 'is_string')));
    if (!$fileIds) {
        throw new UnexpectedValueException("Select at least one file.");
    }
    if (trim($justification) === '') {
        throw new UnexpectedValueException("Describe the results and why they contain no personal data.");
    }

    $entries = [];
    $projectCode = null;
    foreach ($fileIds as $fileId) {
        $file = getGSFile_fromId($fileId);
        if (!$file || ($file['type'] ?? 'file') !== 'file' || !ehdsFileControlled($file) || ehdsIsDatasetFile($file)) {
            throw new UnexpectedValueException("File $fileId cannot be released.");
        }
        if ($projectCode !== null && $projectCode !== $file['project']) {
            throw new UnexpectedValueException("Files of one request must belong to the same project.");
        }
        $projectCode = $file['project'];

        $abs = ehdsUserDataRoot() . '/' . $file['path'];
        if (!is_file($abs)) {
            throw new UnexpectedValueException("File " . basename($file['path']) . " not found on disk.");
        }
        clearstatcache(true, $abs);
        $entries[] = [
            'fileId' => $fileId,
            'path' => $file['path'],
            'name' => basename($file['path']),
            'size' => filesize($abs),
            'mtime' => filemtime($abs),
            'sha256' => hash_file('sha256', $abs),
        ];
    }

    $permit = ehdsActivePermit($projectCode, $_SESSION['internalUserId']);
    if (!$permit || !in_array($_SESSION['userId'], $permit['authorisedUsers'], true)) {
        throw new UnexpectedValueException("No active permit for this project.");
    }

    $request = [
        '_id' => ehdsNewId('OUT'),
        'permitId' => $permit['_id'],
        'projectCode' => $projectCode,
        'ownerInternalId' => $_SESSION['internalUserId'],
        'requestedBy' => $_SESSION['userId'],
        'justification' => trim($justification),
        'files' => $entries,
        'status' => 'pending',
        'createdAt' => new UTCDateTime(),
    ];
    $GLOBALS['ehdsOutputsCol']->insertOne($request);
    ehdsAudit('release.requested', ['requestId' => $request['_id'], 'files' => array_column($entries, 'name')]);

    return $request['_id'];
}

function ehdsDecideRelease(string $id, string $decision, string $comment, bool $confirmNonPersonal): void
{
    ehdsRequire(Permission::ReviewOutput);

    $request = ehdsGetRelease($id);
    if (!$request || $request['status'] !== 'pending') {
        throw new UnexpectedValueException("Request not found or already decided.");
    }

    $set = ['reviewedBy' => $_SESSION['userId'], 'reviewedAt' => new UTCDateTime(), 'reviewComment' => $comment];
    if ($decision === 'approve') {
        if (!$confirmNonPersonal) {
            throw new UnexpectedValueException("Confirm that the files contain only non-personal data (Art. 73(2)).");
        }
        foreach ($request['files'] as $entry) {
            $abs = ehdsUserDataRoot() . '/' . $entry['path'];
            clearstatcache(true, $abs);
            if (!is_file($abs) || filesize($abs) !== $entry['size'] || filemtime($abs) !== $entry['mtime']) {
                throw new UnexpectedValueException("{$entry['name']} changed after the request. Ask the researcher to submit a new one.");
            }
        }

        $days = (int) ($GLOBALS['EHDS_RELEASE_DAYS'] ?? EHDS_DEFAULT_RELEASE_DAYS);
        $set['status'] = 'approved';
        $set['releasedUntil'] = new UTCDateTime((time() + $days * 86400) * 1000);
    } elseif ($decision === 'reject') {
        if (trim($comment) === '') {
            throw new UnexpectedValueException("A justification is required to reject a release.");
        }
        $set['status'] = 'rejected';
    } else {
        throw new UnexpectedValueException("Unknown decision.");
    }

    $GLOBALS['ehdsOutputsCol']->updateOne(['_id' => $id], ['$set' => $set]);
    ehdsAudit('release.' . $decision, ['requestId' => $id, 'comment' => $comment]);
}

/**
 * HDAB reviewer reads a supporting document of a permit application. Path comes from the stored permit.
 */
function ehdsStreamApplicationDoc(string $permitId, string $kind): void
{
    ehdsRequire(Permission::DecidePermit);

    $permit = ehdsGetPermit($permitId);
    $entry = null;
    foreach (($permit['documents'] ?? []) as $candidate) {
        if ($candidate['kind'] === $kind) {
            $entry = $candidate;
        }
    }
    if (!$entry) {
        throw new UnexpectedValueException("Document not part of this application.");
    }

    $dir = realpath(ehdsRoot() . '/applications/' . $permitId);
    $abs = $dir ? realpath($dir . '/' . $entry['stored']) : false;
    if (!$abs || strpos($abs, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($abs)) {
        throw new UnexpectedValueException("Document not available.");
    }

    ehdsAudit('permit.document_read', ['permitId' => $permitId, 'kind' => $kind]);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $entry['name']) . '"');
    header('Content-Length: ' . filesize($abs));
    readfile($abs);
    exit(0);
}

/**
 * HDAB reviewer reads a requested file. Path comes from the stored request, never from user input.
 */
function ehdsStreamForReview(string $requestId, string $fileId): void
{
    ehdsRequire(Permission::ReviewOutput);

    $request = ehdsGetRelease($requestId);
    $entry = null;
    foreach (($request['files'] ?? []) as $candidate) {
        if ($candidate['fileId'] === $fileId) {
            $entry = $candidate;
        }
    }
    if (!$entry) {
        throw new UnexpectedValueException("File not part of this request.");
    }

    $abs = realpath(ehdsUserDataRoot() . '/' . $entry['path']);
    $root = realpath(ehdsUserDataRoot());
    if (!$abs || !$root || strpos($abs, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($abs)) {
        throw new UnexpectedValueException("File not available.");
    }

    ehdsAudit('release.review_read', ['requestId' => $requestId, 'file' => $entry['name']]);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $entry['name']) . '"');
    header('Content-Length: ' . filesize($abs));
    readfile($abs);
    exit(0);
}


/////////////////////////////////
/////// Shared research projects (one project per permit, several authorised researchers)
/////////////////////////////////

/**
 * A permit project belongs to a dedicated, non-login owner account (permit.projectOwnerId), not to a person.
 * Authorised researchers "enter" the project: while inside, the session works as that owner for files and jobs
 * (so every existing ownership rule keeps working), while the person stays identified by e-mail in permits,
 * audit log and release requests. Roles: the principal investigator (who applied) and investigators.
 */
const EHDS_ROLE_PI = 'pi';
const EHDS_ROLE_INVESTIGATOR = 'investigator';

function ehdsMemberRole(array $permit, ?string $email): ?string
{
    if (!$email) {
        return null;
    }
    if (($permit['principalInvestigator'] ?? null) === $email) {
        return EHDS_ROLE_PI;
    }

    return in_array($email, (array) ($permit['authorisedUsers'] ?? []), true) ? EHDS_ROLE_INVESTIGATOR : null;
}

function ehdsIsSharedPermit(array $permit): bool
{
    return !empty($permit['projectOwnerId']);
}

/** Context of the shared project the session is working in, or null. */
function ehdsContext(): ?array
{
    return !empty($_SESSION['ehds_ctx']) ? $_SESSION['ehds_ctx'] : null;
}

function ehdsContextRole(): ?string
{
    return ehdsContext()['role'] ?? null;
}

/**
 * Creates the owner account's workspace and the project folder of a shared permit (no sample data).
 * Returns the id of the project directory.
 */
function ehdsProvisionProject(array $permit): string
{
    $owner = $permit['projectOwnerId'];
    $code = $permit['projectCode'];

    $previous = $_SESSION['internalUserId'] ?? null;
    $_SESSION['internalUserId'] = $owner;
    try {
        $dirId = setUserWorkSpace($code, $owner, [
            'name' => $permit['projectName'],
            'description' => $permit['projectDescription'] ?? ('Shared research project of permit ' . $permit['_id']),
            'keywords' => 'ehds',
            'project_type' => 'ehds',
        ], '');
        foreach (['uploads' => 'Uploaded non-personal material', 'repository' => 'Remote non-personal material'] as $dir => $description) {
            $rel = "$owner/$code/$dir";
            ehdsEnsureWorkspaceDir($code, $rel);
            addMetadataToFile(getGSFileId_fromPath($rel), ['expiration' => -1, 'description' => $description]);
        }
    } finally {
        $_SESSION['internalUserId'] = $previous;
    }

    return $dirId;
}

/**
 * Start working in the shared project of a permit (the person must be one of its authorised researchers).
 */
function ehdsEnterProject(string $permitId): void
{
    ehdsRequire(Permission::RequestPermit);

    $permit = ehdsGetPermit($permitId);
    $role = $permit ? ehdsMemberRole($permit, $_SESSION['userId'] ?? null) : null;
    if (!$permit || !ehdsIsSharedPermit($permit) || !$role) {
        throw new UnexpectedValueException("Project not found.");
    }
    if (!ehdsPermitIsActive($permit) || empty($permit['projectDirId'])) {
        throw new UnexpectedValueException("The permit of this project is not active.");
    }

    $user = getUserById($_SESSION['userId']);
    if (!$user) {
        throw new UnexpectedValueException("User not found.");
    }

    // remember the person's own workspace, to restore it when leaving (kept on the server, not in the session)
    // (written once: a second entry, e.g. from another browser, must not overwrite it with the shared project)
    if (!$GLOBALS['ehdsContextsCol']->findOne(['_id' => $_SESSION['userId']])) {
        $GLOBALS['ehdsContextsCol']->updateOne(
            ['_id' => $_SESSION['userId']],
            ['$set' => ['home' => ['dataDir' => $user->getDataDir(), 'activeProject' => $user->getActiveProject()], 'permitId' => $permitId, 'since' => new UTCDateTime()]],
            ['upsert' => true]
        );
    }
    if (!ehdsContext()) {
        $_SESSION['ehds_home_internal'] = $_SESSION['internalUserId'];
    }

    $_SESSION['ehds_ctx'] = [
        'permitId' => $permitId,
        'projectCode' => $permit['projectCode'],
        'projectName' => $permit['projectName'],
        'ownerInternalId' => $permit['projectOwnerId'],
        'role' => $role,
    ];
    $_SESSION['internalUserId'] = $permit['projectOwnerId'];

    $user->setActiveProject($permit['projectCode']);
    $user->setDataDir($permit['projectDirId']);
    modifyUser($user->get_id(), ['activeProject' => $permit['projectCode'], 'dataDir' => $permit['projectDirId']]);

    ehdsAudit('project.entered', ['permitId' => $permitId, 'projectCode' => $permit['projectCode'], 'role' => $role]);
}

/**
 * Go back to the person's own workspace. Also used when the permit stops being valid and at login.
 */
function ehdsLeaveProject(?string $reason = null): void
{
    $email = $_SESSION['userId'] ?? null;
    $ctx = ehdsContext();

    if ($email) {
        $saved = $GLOBALS['ehdsContextsCol']->findOne(['_id' => $email]);
        if ($saved && !empty($saved['home'])) {
            modifyUser($email, ['activeProject' => $saved['home']['activeProject'], 'dataDir' => $saved['home']['dataDir']]);
        }
        $GLOBALS['ehdsContextsCol']->deleteOne(['_id' => $email]);
    }
    if (!empty($_SESSION['ehds_home_internal'])) {
        $_SESSION['internalUserId'] = $_SESSION['ehds_home_internal'];
    }
    unset($_SESSION['ehds_ctx'], $_SESSION['ehds_home_internal']);

    if ($ctx) {
        ehdsAudit('project.left', ['permitId' => $ctx['permitId'], 'projectCode' => $ctx['projectCode'], 'reason' => $reason]);
    }
}

/**
 * Called on every request (session.inc): keeps the session inside the shared project while the permit is valid
 * and the person is still one of its researchers, otherwise sends the person back to their own workspace.
 */
function ehdsApplyContext(): void
{
    $ctx = ehdsContext();
    if (!$ctx || empty($_SESSION['userId'])) {
        return;
    }

    $permit = ehdsGetPermit($ctx['permitId']);
    if ($permit && ehdsIsSharedPermit($permit) && ($permit['status'] ?? '') === 'approved'
        && ehdsMemberRole($permit, $_SESSION['userId']) !== null) {
        $_SESSION['internalUserId'] = $permit['projectOwnerId'];
        return;
    }

    ehdsLeaveProject('permit no longer valid or membership removed');
}

/**
 * At login the session starts in the person's own workspace: restore anything left over from a session that
 * ended inside a shared project (the person's selected project is stored with the user).
 */
function ehdsResetContextAtLogin(): void
{
    unset($_SESSION['ehds_ctx'], $_SESSION['ehds_home_internal']);
    $email = $_SESSION['userId'] ?? null;
    if (!$email) {
        return;
    }
    $saved = $GLOBALS['ehdsContextsCol']->findOne(['_id' => $email]);
    if ($saved && !empty($saved['home'])) {
        modifyUser($email, ['activeProject' => $saved['home']['activeProject'], 'dataDir' => $saved['home']['dataDir']]);
    }
    $GLOBALS['ehdsContextsCol']->deleteOne(['_id' => $email]);
}

/**
 * Project management inside a shared project: only the principal investigator may edit its name and
 * description; creating, deleting or switching to other projects is not possible while inside.
 */
function ehdsGuardProjectManagement(string $op, ?string $projectId): void
{
    $ctx = ehdsContext();
    if (!$ctx) {
        return;
    }
    $permit = ehdsGetPermit($ctx['permitId']);
    if ($op === 'edit' && $ctx['role'] === EHDS_ROLE_PI && $permit && ($permit['projectDirId'] ?? null) === $projectId) {
        return;
    }
    ehdsAudit('project.manage_denied', ['op' => $op, 'projectId' => $projectId]);
    throw new UnexpectedValueException("Not allowed in a shared research project: " . ($op === 'edit' ? "only the principal investigator can edit the project." : "projects cannot be created, deleted or switched here. Leave the shared project first."));
}

/////////////////////////////////
/////// Egress / launch / move gates
/////////////////////////////////

function ehdsIsDatasetFile(array $file): bool
{
    return !empty($file['ehds_dataset']);
}

function ehdsFileControlled(array $file): bool
{
    return ehdsIsDatasetFile($file) || ehdsIsControlledProject($file['project'] ?? null, $file['owner'] ?? null);
}

function ehdsProjectCodeFromPath(string $path): ?string
{
    return preg_match('#(?:^|/)(__PROJ[^/]+)(?:/|$)#', $path, $m) ? $m[1] : null;
}

/**
 * Files the researcher imported themselves (uploaded from outside, e.g. dictionaries or code mappings) are
 * recorded with size, modification time and sha256. While unchanged they are the researcher's own material and
 * need no release; once anything modifies them they become controlled like any output.
 */
function ehdsRecordImport(?string $fileId): void
{
    if (!$fileId) {
        return;
    }
    $file = $GLOBALS['filesCol']->findOne(['_id' => $fileId]);
    if (!$file || ($file['type'] ?? 'file') === 'dir' || !empty($file['ehds_dataset'])) {
        return;
    }
    $abs = ehdsUserDataRoot() . '/' . $file['path'];
    clearstatcache(true, $abs);
    if (!is_file($abs)) {
        return;
    }
    $GLOBALS['filesCol']->updateOne(['_id' => $fileId], ['$set' => ['ehds_import' => [
        'size' => filesize($abs),
        'mtime' => filemtime($abs),
        'sha256' => hash_file('sha256', $abs),
        'at' => new UTCDateTime(),
        'by' => $_SESSION['userId'] ?? null,
    ]]]);
    if (ehdsIsControlledProject($file['project'] ?? null, $file['owner'] ?? null)) {
        ehdsAudit('import.recorded', ['fileId' => $fileId, 'name' => basename($file['path']), 'sha256' => hash_file('sha256', $abs)]);
    }
}

/** True when the file was imported by the researcher and has not changed since. */
function ehdsImportUnchanged(array $file): bool
{
    $import = $file['ehds_import'] ?? null;
    if (!$import || ehdsIsDatasetFile($file)) {
        return false;
    }
    $abs = ehdsUserDataRoot() . '/' . $file['path'];
    clearstatcache(true, $abs);

    return is_file($abs)
        && filesize($abs) === (int) $import['size']
        && filemtime($abs) === (int) $import['mtime']
        && hash_equals((string) $import['sha256'], hash_file('sha256', $abs));
}

/** Imported files in permit-bound projects, for the HDAB: [file docs with 'unchanged' flag]. */
function ehdsListImports(): array
{
    $out = [];
    foreach ($GLOBALS['filesCol']->find(['ehds_import' => ['$exists' => true]], ['sort' => ['ehds_import.at' => -1], 'limit' => 500]) as $file) {
        if (!ehdsIsControlledProject($file['project'] ?? null, $file['owner'] ?? null)) {
            continue;
        }
        $file['unchanged'] = ehdsImportUnchanged($file);
        $out[] = $file;
    }

    return $out;
}

/** HDAB downloads an imported file for review (audited, always as attachment). */
function ehdsStreamImportForReview(string $fileId): void
{
    ehdsRequire(Permission::ReviewOutput);

    $file = $GLOBALS['filesCol']->findOne(['_id' => $fileId, 'ehds_import' => ['$exists' => true]]);
    if (!$file) {
        throw new UnexpectedValueException("Imported file not found.");
    }
    $abs = realpath(ehdsUserDataRoot() . '/' . $file['path']);
    $root = realpath(ehdsUserDataRoot());
    if (!$abs || !$root || strpos($abs, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($abs)) {
        throw new UnexpectedValueException("File not available.");
    }
    ehdsAudit('import.review_read', ['fileId' => $fileId, 'name' => basename($file['path']), 'unchanged' => ehdsImportUnchanged($file)]);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', basename($file['path'])) . '"');
    header('Content-Length: ' . filesize($abs));
    readfile($abs);
    exit(0);
}

/**
 * Blocks any transfer of a controlled file to the researcher unless the HDAB released it
 * and it is unchanged since. Non-controlled files are not affected.
 */
function ehdsAssertCanEgress(array $file, string $action = 'download'): void
{
    if (!ehdsFileControlled($file)) {
        return;
    }

    $deny = function (string $why) use ($file, $action) {
        ehdsAudit('egress.denied', ['fileId' => $file['_id'] ?? null, 'action' => $action, 'why' => $why]);
        throw new UnexpectedValueException("Not allowed: $why");
    };

    if (($file['type'] ?? 'file') !== 'file') {
        $deny("directories in a permit-bound project cannot be downloaded; request release of individual files.");
    }
    if (ehdsIsDatasetFile($file)) {
        $deny("source datasets cannot leave the secure processing environment.");
    }

    $permit = ehdsActivePermit($file['project'], $file['owner']);
    if (!$permit) {
        $deny("the data permit of this project is not active.");
    }

    $abs = ehdsUserDataRoot() . '/' . $file['path'];
    clearstatcache(true, $abs);
    if (!is_file($abs)) {
        $deny("file not found.");
    }

    if (ehdsImportUnchanged($file)) {
        ehdsAudit('egress.allowed', ['fileId' => $file['_id'], 'action' => $action, 'basis' => 'imported, unchanged']);
        return;
    }

    $release = $GLOBALS['ehdsOutputsCol']->findOne([
        'permitId' => $permit['_id'],
        'status' => 'approved',
        'releasedUntil' => ['$gt' => new UTCDateTime()],
        'files' => ['$elemMatch' => ['fileId' => $file['_id'], 'size' => filesize($abs), 'mtime' => filemtime($abs)]],
    ]);
    if (!$release) {
        $deny("this file needs HDAB authorisation. Request a release first.");
    }

    ehdsAudit('egress.allowed', ['fileId' => $file['_id'], 'action' => $action, 'requestId' => $release['_id']]);
}

/**
 * Viewing file content in the browser is a transfer as well.
 */
function ehdsAssertCanView(array $file): void
{
    if (!ehdsFileControlled($file)) {
        return;
    }
    if (ehdsInlineViewAllowed() && !ehdsIsDatasetFile($file) && ($file['type'] ?? 'file') === 'file') {
        return;
    }

    ehdsAssertCanEgress($file, 'view');
}

/**
 * Same check for a request that addresses a file by path instead of id.
 */
function ehdsAssertCanReadPath(string $realPath): void
{
    $rel = ltrim(substr($realPath, strlen(ehdsUserDataRoot())), '/');
    $file = $GLOBALS['filesCol']->findOne(['path' => $rel, 'owner' => $_SESSION['internalUserId']]);
    if ($file) {
        ehdsAssertCanView($file);
        return;
    }

    $code = ehdsProjectCodeFromPath($rel);
    if ($code && ehdsIsControlledProject($code, $_SESSION['internalUserId']) && !ehdsInlineViewAllowed()) {
        ehdsAudit('egress.denied', ['path' => $rel, 'action' => 'view', 'why' => 'unregistered file in controlled project']);
        throw new UnexpectedValueException("Not allowed: files of a permit-bound project can only be released through the HDAB.");
    }
}

/**
 * Files of a controlled project cannot be moved to another project, source datasets cannot be moved at all.
 */
function ehdsAssertCanMove(array $file, string $targetDir): void
{
    if (!ehdsFileControlled($file)) {
        return;
    }
    if (ehdsIsDatasetFile($file)) {
        throw new UnexpectedValueException("Source dataset files cannot be moved.");
    }
    if (ehdsProjectCodeFromPath($targetDir) !== ($file['project'] ?? null)) {
        ehdsAudit('move.denied', ['fileId' => $file['_id'] ?? null, 'target' => $targetDir]);
        throw new UnexpectedValueException("Files of a permit-bound project cannot leave that project.");
    }
}

/**
 * Jobs that touch EHDS data run only in their own permit-bound project, with an active permit,
 * for a named user and an allowed tool. Interactive tools must be listed explicitly.
 */
function ehdsAssertCanLaunch(array $tool, array $inputFiles, string $project): void
{
    $owner = $_SESSION['internalUserId'];
    $controlledInputs = array_filter($inputFiles, 'ehdsFileControlled');
    if (!$controlledInputs && !ehdsIsControlledProject($project, $owner)) {
        return;
    }

    foreach ($controlledInputs as $file) {
        if (($file['project'] ?? null) !== $project) {
            throw new UnexpectedValueException("Jobs using EHDS data must run in the project of their permit.");
        }
    }

    $permit = ehdsActivePermit($project, $owner);
    if (!$permit) {
        throw new UnexpectedValueException("The data permit of this project is not active.");
    }
    if (!in_array($_SESSION['userId'], $permit['authorisedUsers'], true)) {
        throw new UnexpectedValueException("You are not an authorised user of this permit.");
    }

    $toolId = $tool['_id'] ?? '';
    $allowed = (array) ($permit['allowedTools'] ?? []);
    $interactive = !empty($tool['infrastructure']['interactive']);
    if (($interactive && !in_array($toolId, $allowed, true)) || (!$interactive && $allowed && !in_array($toolId, $allowed, true))) {
        ehdsAudit('job.denied', ['tool' => $toolId, 'project' => $project]);
        throw new UnexpectedValueException("Tool '$toolId' is not allowed by the data permit of this project.");
    }

    ehdsAudit('job.launch', ['tool' => $toolId, 'project' => $project, 'permitId' => $permit['_id']]);
}


/**
 * File of the logged-in user by id (merged with its metadata), or an error.
 */
function ehdsRequireFile($fileId): array
{
    $file = is_string($fileId) ? getGSFile_fromId($fileId) : null;
    if (!$file) {
        throw new UnexpectedValueException("File not found.");
    }

    return $file;
}
