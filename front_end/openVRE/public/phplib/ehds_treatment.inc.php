<?php

/**
 * EHDS variable classification and data treatment (anonymisation / pseudonymisation) for tabular files.
 *
 * Pure functions: no database or session access, so they can be tested on their own.
 * Regulation (EU) 2025/327: the HDAB provides data anonymised where the purpose allows it and pseudonymised
 * otherwise (Art. 66(2)-(3)); pseudonymisation or anonymisation is one of its tasks (Art. 57(1)(b)).
 */

const EHDS_VAR_CLASSES = [
    'direct_identifier' => 'Direct identifier (name, ID number, e-mail...)',
    'quasi_identifier' => 'Quasi-identifier (age, postcode, dates...)',
    'special_category' => 'Special category (health, genetic...)',
    'other_personal' => 'Other personal data',
    'non_personal' => 'Non-personal',
];

// method => [label, parameter label or null]
const EHDS_TREATMENT_METHODS = [
    'none' => ['Keep as is', null],
    'drop' => ['Remove column', null],
    'pseudonymise' => ['Pseudonymise (keyed hash)', null],
    'generalise_number' => ['Generalise number into bands', 'band width'],
    'generalise_date' => ['Generalise date', 'year or month'],
    'truncate' => ['Truncate text', 'characters to keep'],
    'suppress_rare' => ['Group rare values as OTHER', 'minimum count'],
];

const EHDS_DEFAULT_K = 5;

function ehdsIsTabularName(string $name): bool
{
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['csv', 'tsv'], true);
}

function ehdsDetectDelimiter(string $path): string
{
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'tsv') {
        return "\t";
    }
    $fh = fopen($path, 'rb');
    $line = $fh ? (string) fgets($fh) : '';
    if ($fh) {
        fclose($fh);
    }
    $best = ',';
    $max = -1;
    foreach ([',', ';', "\t"] as $candidate) {
        $count = substr_count($line, $candidate);
        if ($count > $max) {
            $max = $count;
            $best = $candidate;
        }
    }

    return $best;
}

function ehdsReadRow($fh, string $delimiter)
{
    return fgetcsv($fh, 0, $delimiter, '"', '');
}

/** Column names of a tabular file (first line). */
function ehdsTableColumns(string $path): array
{
    $fh = fopen($path, 'rb');
    if (!$fh) {
        throw new UnexpectedValueException("Cannot read the file.");
    }
    $header = ehdsReadRow($fh, ehdsDetectDelimiter($path));
    fclose($fh);
    if (!$header || $header === [null]) {
        return [];
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

    return array_map(fn($c) => trim((string) $c), $header);
}

/**
 * Smallest group of rows sharing the same values of the quasi-identifier columns (k of k-anonymity).
 * Returns ['rows', 'groups', 'k', 'below_k_rows'] (below_k_rows = rows in groups smaller than $threshold).
 */
function ehdsKAnonymity(string $path, array $qiColumns, int $threshold = EHDS_DEFAULT_K): array
{
    $delimiter = ehdsDetectDelimiter($path);
    $fh = fopen($path, 'rb');
    $header = ehdsReadRow($fh, $delimiter);
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
    $header = array_map('trim', $header);

    $idx = [];
    foreach ($qiColumns as $c) {
        $i = array_search($c, $header, true);
        if ($i !== false) {
            $idx[] = $i;
        }
    }

    $rows = 0;
    $groups = [];
    while (($row = ehdsReadRow($fh, $delimiter)) !== false) {
        if ($row === [null]) {
            continue;
        }
        $rows++;
        $key = '';
        foreach ($idx as $i) {
            $key .= ($row[$i] ?? '') . "\x1f";
        }
        $groups[$key] = ($groups[$key] ?? 0) + 1;
    }
    fclose($fh);

    if (!$idx || !$groups) {
        return ['rows' => $rows, 'groups' => count($groups), 'k' => null, 'below_k_rows' => 0, 'qi' => []];
    }

    $below = 0;
    foreach ($groups as $n) {
        if ($n < $threshold) {
            $below += $n;
        }
    }

    return ['rows' => $rows, 'groups' => count($groups), 'k' => min($groups), 'below_k_rows' => $below, 'qi' => array_values($qiColumns)];
}

/** Validates one treatment definition, returns it normalised or throws. */
function ehdsNormaliseTreatment(string $column, string $method, $param): array
{
    if (!isset(EHDS_TREATMENT_METHODS[$method])) {
        throw new UnexpectedValueException("Unknown treatment '$method' for column '$column'.");
    }
    $param = is_scalar($param) ? trim((string) $param) : '';

    switch ($method) {
        case 'generalise_number':
            if (!is_numeric($param) || (float) $param <= 0) {
                throw new UnexpectedValueException("Column '$column': the band width must be a positive number.");
            }
            return ['method' => $method, 'param' => $param + 0];
        case 'generalise_date':
            if (!in_array($param, ['year', 'month'], true)) {
                throw new UnexpectedValueException("Column '$column': choose 'year' or 'month'.");
            }
            return ['method' => $method, 'param' => $param];
        case 'truncate':
        case 'suppress_rare':
            if (!ctype_digit($param) || (int) $param < 1) {
                throw new UnexpectedValueException("Column '$column': enter a whole number of at least 1.");
            }
            return ['method' => $method, 'param' => (int) $param];
        default:
            return ['method' => $method, 'param' => null];
    }
}

function ehdsGeneraliseNumber(string $value, $width): string
{
    if ($value === '') {
        return '';
    }
    if (!is_numeric($value)) {
        return '';
    }
    $v = (float) $value;
    $lo = floor($v / $width) * $width;
    if (is_int($width) && floor($lo) == $lo) {
        return (int) $lo . '-' . ((int) $lo + $width - 1);
    }

    return $lo . '-' . ($lo + $width);
}

function ehdsGeneraliseDate(string $value, string $level): string
{
    if ($value === '') {
        return '';
    }
    $date = date_create_immutable($value);
    if (!$date) {
        return '';
    }

    return $date->format($level === 'year' ? 'Y' : 'Y-m');
}

/**
 * Applies treatments to one tabular file.
 * $treatments: column => ['method' => ..., 'param' => ...]. $key: secret for pseudonymisation.
 * Returns a report; writes $out unless $out is null (preview).
 */
function ehdsApplyTreatments(string $in, ?string $out, array $treatments, string $key, array $qiColumns = []): array
{
    $delimiter = ehdsDetectDelimiter($in);
    $fh = fopen($in, 'rb');
    if (!$fh) {
        throw new UnexpectedValueException("Cannot read the file.");
    }
    $header = ehdsReadRow($fh, $delimiter);
    if (!$header || $header === [null]) {
        fclose($fh);
        throw new UnexpectedValueException("The file has no header row.");
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
    $header = array_map('trim', $header);

    foreach (array_keys($treatments) as $column) {
        if (!in_array($column, $header, true)) {
            fclose($fh);
            throw new UnexpectedValueException("Column '$column' does not exist in the file.");
        }
    }

    // Pass 1: value counts for the columns that need them
    $counts = [];
    foreach ($treatments as $column => $t) {
        if ($t['method'] === 'suppress_rare') {
            $counts[$column] = [];
        }
    }
    if ($counts) {
        while (($row = ehdsReadRow($fh, $delimiter)) !== false) {
            if ($row === [null]) {
                continue;
            }
            foreach ($counts as $column => $_) {
                $v = (string) ($row[array_search($column, $header, true)] ?? '');
                $counts[$column][$v] = ($counts[$column][$v] ?? 0) + 1;
            }
        }
        rewind($fh);
        ehdsReadRow($fh, $delimiter);
    }

    $keep = [];
    foreach ($header as $i => $column) {
        if (($treatments[$column]['method'] ?? 'none') !== 'drop') {
            $keep[$i] = $column;
        }
    }

    $outFh = null;
    if ($out !== null) {
        $outFh = fopen($out, 'wb');
        if (!$outFh) {
            fclose($fh);
            throw new UnexpectedValueException("Cannot write the treated file.");
        }
        fputcsv($outFh, array_values($keep), $delimiter, '"', '');
    }

    $rows = 0;
    while (($row = ehdsReadRow($fh, $delimiter)) !== false) {
        if ($row === [null]) {
            continue;
        }
        $rows++;
        $newRow = [];
        foreach ($keep as $i => $column) {
            $v = (string) ($row[$i] ?? '');
            $t = $treatments[$column] ?? ['method' => 'none', 'param' => null];
            switch ($t['method']) {
                case 'pseudonymise':
                    $v = $v === '' ? '' : 'P' . substr(hash_hmac('sha256', $v, $key . '|' . $column), 0, 16);
                    break;
                case 'generalise_number':
                    $v = ehdsGeneraliseNumber($v, $t['param']);
                    break;
                case 'generalise_date':
                    $v = ehdsGeneraliseDate($v, $t['param']);
                    break;
                case 'truncate':
                    $v = mb_substr($v, 0, $t['param']);
                    break;
                case 'suppress_rare':
                    if ($v !== '' && ($counts[$column][$v] ?? 0) < $t['param']) {
                        $v = 'OTHER';
                    }
                    break;
            }
            $newRow[] = $v;
        }
        if ($outFh) {
            fputcsv($outFh, $newRow, $delimiter, '"', '');
        }
    }
    fclose($fh);
    if ($outFh) {
        fclose($outFh);
    }

    $dropped = array_values(array_filter(array_keys($treatments), fn($c) => $treatments[$c]['method'] === 'drop'));
    $qiAfter = array_values(array_filter($qiColumns, fn($c) => !in_array($c, $dropped, true)));

    $report = [
        'rows' => $rows,
        'dropped' => $dropped,
        'treated' => array_values(array_filter(array_keys($treatments), fn($c) => !in_array($treatments[$c]['method'], ['none', 'drop'], true))),
        'kBefore' => ehdsKAnonymity($in, $qiColumns),
        'kAfter' => null,
    ];
    if ($out !== null) {
        $report['kAfter'] = ehdsKAnonymity($out, $qiAfter);
    } else {
        // Preview: treat into a temporary file only to measure k after
        $tmp = tempnam(sys_get_temp_dir(), 'ehdsprev');
        try {
            ehdsApplyTreatments($in, $tmp, $treatments, $key, $qiColumns);
            $report['kAfter'] = ehdsKAnonymity($tmp, $qiAfter);
        } finally {
            @unlink($tmp);
        }
    }

    return $report;
}

/** One-line description of a treatment specification, for the dataset's "preparation" field. */
function ehdsDescribeTreatments(array $treatments): string
{
    $parts = [];
    foreach ($treatments as $column => $t) {
        switch ($t['method']) {
            case 'none':
                break;
            case 'drop':
                $parts[] = "$column removed";
                break;
            case 'pseudonymise':
                $parts[] = "$column pseudonymised";
                break;
            case 'generalise_number':
                $parts[] = "$column generalised into bands of {$t['param']}";
                break;
            case 'generalise_date':
                $parts[] = "$column generalised to {$t['param']}";
                break;
            case 'truncate':
                $parts[] = "$column truncated to {$t['param']} characters";
                break;
            case 'suppress_rare':
                $parts[] = "$column rare values (< {$t['param']}) grouped as OTHER";
                break;
        }
    }

    return $parts ? implode('; ', $parts) : 'no changes';
}
