<?php

// Logic test for ehds.inc.php with in-memory collections and stubbed workspace helpers.
// php -d error_reporting=E_ALL ehds_test.php <repo public dir>

namespace MongoDB\BSON {
    class UTCDateTime
    {
        public int $ms;
        public function __construct($ms = null)
        {
            $this->ms = $ms === null ? (int) (microtime(true) * 1000) : (int) $ms;
        }
        public function toDateTime(): \DateTime
        {
            return (new \DateTime('@' . intdiv($this->ms, 1000)));
        }
    }
}

namespace {

    use MongoDB\BSON\UTCDateTime;

    $public = $argv[1];
    require "$public/phplib/classes/Permission.php";

    class MemCol
    {
        public array $docs = [];
        private function val($doc, $key)
        {
            return $doc[$key] ?? null;
        }
        private static function cmp($v)
        {
            return $v instanceof UTCDateTime ? $v->ms : $v;
        }
        public function match(array $doc, array $filter): bool
        {
            foreach ($filter as $k => $cond) {
                $v = $this->val($doc, $k);
                if (is_array($cond) && $cond && array_keys($cond)[0][0] === '$') {
                    foreach ($cond as $op => $arg) {
                        switch ($op) {
                            case '$in':
                                if (!in_array($v, $arg, true)) return false;
                                break;
                            case '$gt':
                                if (!($v !== null && self::cmp($v) > self::cmp($arg))) return false;
                                break;
                            case '$lt':
                                if (!($v !== null && self::cmp($v) < self::cmp($arg))) return false;
                                break;
                            case '$elemMatch':
                                $ok = false;
                                foreach ((array) $v as $el) {
                                    if ($this->match($el, $arg)) $ok = true;
                                }
                                if (!$ok) return false;
                                break;
                            case '$not':
                                break; // regex filters are only used by the page
                            default:
                                throw new Exception("op $op");
                        }
                    }
                } elseif ($v !== $cond) {
                    return false;
                }
            }
            return true;
        }
        public function find(array $filter = [], array $opts = [])
        {
            $out = array_values(array_filter($this->docs, fn($d) => $this->match($d, $filter)));
            return new ArrayIterator($out);
        }
        public function findOne(array $filter = [], array $opts = [])
        {
            foreach ($this->docs as $d) {
                if ($this->match($d, $filter)) return $d;
            }
            return null;
        }
        public function countDocuments(array $filter = [])
        {
            return iterator_count($this->find($filter));
        }
        public function insertOne(array $doc)
        {
            $this->docs[$doc['_id'] ?? uniqid()] = $doc;
        }
        public function updateOne(array $filter, array $update, array $opts = [])
        {
            foreach ($this->docs as $id => $d) {
                if ($this->match($d, $filter)) {
                    $this->apply($id, $update);
                    return;
                }
            }
            if (!empty($opts['upsert'])) {
                $this->docs[$filter['_id']] = ['_id' => $filter['_id']];
                $this->apply($filter['_id'], $update);
            }
        }
        public function updateMany(array $filter, array $update)
        {
            foreach ($this->docs as $id => $d) {
                if ($this->match($d, $filter)) $this->apply($id, $update);
            }
        }
        private function apply($id, $update)
        {
            foreach ($update['$set'] ?? [] as $k => $v) $this->docs[$id][$k] = $v;
            foreach ($update['$push'] ?? [] as $k => $v) {
                $this->docs[$id][$k] = array_merge($this->docs[$id][$k] ?? [], $v['$each']);
            }
            foreach ($update['$addToSet'] ?? [] as $k => $v) {
                $this->docs[$id][$k][] = $v;
            }
        }
        public function deleteOne(array $f)
        {
            foreach ($this->docs as $id => $d) {
                if ($this->match($d, $f)) {
                    unset($this->docs[$id]);
                    return;
                }
            }
        }
    }

    // ---- environment
    $base = sys_get_temp_dir() . '/ehds_test_' . getmypid();
    mkdir("$base/userdata/RES1/__PROJ1", 0775, true);
    mkdir("$base/userdata/RES1/__PROJ2", 0775, true);
    $GLOBALS['shared'] = "$base/";
    $GLOBALS['userDataDir'] = "$base/userdata/";
    foreach (['ehdsDatasetsCol', 'ehdsPermitsCol', 'ehdsOutputsCol', 'ehdsAuditCol', 'filesCol', 'filesMetaCol'] as $c) {
        $GLOBALS[$c] = new MemCol();
    }

    $perms = [];
    foreach (json_decode(file_get_contents(dirname($public, 3) . '/mongodb/init_documents/role_permissions.json'), true) as $r) {
        $perms[$r['_id']] = $r['permissions'];
    }
    $users = ['holder@x' => ['ehds-data-holder'], 'hdab@x' => ['ehds-hdab'], 'res@x' => ['ehds-data-user'], 'plain@x' => ['user']];
    function getUserPermissions($id)
    {
        global $users, $perms;
        $o = [];
        foreach ($users[$id] as $r) $o = array_merge($o, $perms[$r]);
        return array_unique($o);
    }
    function sanitizeString($s)
    {
        return is_string($s) ? strip_tags(trim($s)) : $s;
    }
    function cleanName($s)
    {
        return preg_replace('/[\(\) \/\,\#\@\>\<\$\%\&\!\?\*\'\"\{\}\:\;]/', '-', $s);
    }
    function getUserById($id)
    {
        return new class {
            function getInstitution()
            {
                return 'Org';
            }
        };
    }
    function getProjects_byOwner()
    {
        return ['P1ID' => ['name' => 'Proj1', 'path' => 'RES1/__PROJ1'], 'P2ID' => ['name' => 'Proj2', 'path' => 'RES1/__PROJ2']];
    }
    function getGSFile_fromId($id)
    {
        $f = $GLOBALS['filesCol']->findOne(['_id' => $id, 'owner' => $_SESSION['internalUserId']]);
        if (!$f) return null;
        return array_merge($f, $GLOBALS['filesMetaCol']->findOne(['_id' => $id]) ?? []);
    }
    function getGSFileId_fromPath($p, $asRoot = 0)
    {
        if (in_array($p, ['RES1/__PROJ1', 'RES1/__PROJ2'])) return 'dir-' . $p;
        $f = $GLOBALS['filesCol']->findOne(['path' => $p]);
        return $f['_id'] ?? null;
    }
    $GLOBALS['dirsMade'] = [];
    function createGSDirBNS($code, $rel, $asRoot)
    {
        $GLOBALS['dirsMade'][] = $rel;
        return 'dir-' . $rel;
    }
    function uploadGSFileBNS($code, $rel, $abs, $attrs, $meta)
    {
        $id = 'F' . count($GLOBALS['filesCol']->docs);
        $GLOBALS['filesCol']->insertOne($attrs + ['_id' => $id, 'path' => $rel, 'project' => $code, 'type' => 'file']);
        $GLOBALS['filesMetaCol']->insertOne(['_id' => $id] + $meta);
        return $id;
    }
    function deleteGSFileBNS($id, $asRoot = 0)
    {
        $GLOBALS['filesCol']->deleteOne(['_id' => $id]);
        $GLOBALS['filesMetaCol']->deleteOne(['_id' => $id]);
    }

    require "$public/phplib/ehds.inc.php";

    function as_user($u, $internal = null)
    {
        $_SESSION = ['userId' => $u, 'internalUserId' => $internal ?? ($u === 'res@x' ? 'RES1' : 'OTHER')];
    }
    $fail = 0;
    $n = 0;
    function ok($cond, $name)
    {
        global $fail, $n;
        $n++;
        if (!$cond) {
            $fail++;
            echo "FAIL: $name\n";
        }
    }
    function throws(callable $f, $name, $contains = null)
    {
        global $fail, $n;
        $n++;
        try {
            $f();
        } catch (\Throwable $e) {
            if ($contains === null || stripos($e->getMessage(), $contains) !== false) return;
            $fail++;
            echo "FAIL: $name (wrong message: {$e->getMessage()})\n";
            return;
        }
        $fail++;
        echo "FAIL: $name (no exception)\n";
    }

    // ---- 1 holder
    as_user('holder@x');
    throws(fn() => ehdsHolderUpload(['title' => ''], []), 'holder: title required', 'title');
    throws(fn() => ehdsHolderUpload(['title' => 'T'], []), 'holder: files required', 'at least one file');
    as_user('res@x');
    throws(fn() => ehdsHolderUpload(['title' => 'T'], []), 'researcher cannot upload', 'role');
    as_user('plain@x');
    throws(fn() => ehdsHolderUpload(['title' => 'T'], []), 'plain user cannot upload', 'role');

    // simulate a staged dataset (move_uploaded_file only works for real HTTP uploads)
    mkdir(ehdsStagingRoot() . '/DS1', 0770, true);
    file_put_contents(ehdsStagingRoot() . '/DS1/data.txt', "secret\n");
    $GLOBALS['ehdsDatasetsCol']->insertOne(['_id' => 'DS1', 'title' => 'Cohort', 'description' => '', 'holderOrg' => 'Hosp', 'holderUserId' => 'holder@x', 'dataType' => 'id_list', 'format' => 'TXT', 'state' => 'staged', 'files' => [['name' => 'data.txt', 'size' => 7, 'sha256' => 'x']]]);

    // ---- 2 HDAB dataset decision
    as_user('res@x');
    throws(fn() => ehdsDecideDataset('DS1', 'approve', '', 'anonymised'), 'researcher cannot decide dataset', 'role');
    as_user('hdab@x');
    throws(fn() => ehdsDecideDataset('DS1', 'approve', '', ''), 'approve needs preparation', 'prepared');
    ehdsDecideDataset('DS1', 'approve', 'ok', 'k-anonymised');
    ok(ehdsGetDataset('DS1')['state'] === 'available', 'dataset available');
    ok(is_file(ehdsDatasetsRoot() . '/DS1/data.txt') && !file_exists(ehdsStagingRoot() . '/DS1'), 'dataset moved out of staging');
    ok((fileperms(ehdsDatasetsRoot() . '/DS1/data.txt') & 0777) === 0444, 'dataset file read-only');

    // ---- 3 permit request
    as_user('hdab@x');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => ['DS1'], 'purpose' => 'x']), 'hdab cannot apply', 'role');
    as_user('res@x');
    throws(fn() => ehdsRequestPermit(['project_id' => 'NOPE', 'dataset_ids' => ['DS1'], 'purpose' => 'x']), 'unknown project', 'project');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => [], 'purpose' => 'x']), 'dataset required', 'dataset');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => ['DS1'], 'purpose' => '']), 'purpose required', 'purpose');
    $pid = ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => ['DS1'], 'purpose' => 'study', 'team' => 'a@b.org, nonsense']);
    ok(ehdsGetPermit($pid)['authorisedUsers'] === ['res@x', 'a@b.org'], 'team parsed, PI first');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => ['DS1'], 'purpose' => 'again']), 'one open permit per project', 'already');
    throws(fn() => ehdsAttachPermit($pid), 'cannot attach before approval', 'not active');
    ok(!ehdsIsControlledProject('__PROJ1', 'RES1'), 'not controlled while requested');

    // ---- 4 permit decision
    throws(fn() => ehdsDecidePermit($pid, 'approve', []), 'researcher cannot decide permit', 'role');
    as_user('hdab@x');
    throws(fn() => ehdsDecidePermit($pid, 'approve', ['valid_to' => date('Y-m-d', strtotime('+11 years'))]), 'max 10 years', '10 years');
    throws(fn() => ehdsDecidePermit($pid, 'approve', ['valid_to' => '2001-01-01']), 'end date in the past', 'future');
    throws(fn() => ehdsDecidePermit($pid, 'reject', ['justification' => '']), 'refusal needs justification', 'justification');
    ehdsDecidePermit($pid, 'approve', ['valid_to' => date('Y-m-d', strtotime('+1 year')), 'allowed_tools' => 'mock_tool, rstudio']);
    $permit = ehdsGetPermit($pid);
    ok(ehdsPermitIsActive($permit) && $permit['allowedTools'] === ['mock_tool', 'rstudio'], 'permit active with tools');
    throws(fn() => ehdsDecidePermit($pid, 'reject', ['justification' => 'x']), 'cannot decide twice', 'not awaiting');
    ok(ehdsIsControlledProject('__PROJ1', 'RES1'), 'project controlled after approval');

    // ---- 5 attach
    as_user('res@x');
    $linked = ehdsAttachPermit($pid);
    $link = "$base/userdata/RES1/__PROJ1/ehds/DS1/data.txt";
    ok($linked === 1 && is_file($link), 'dataset linked into project');
    ok(fileinode($link) === fileinode(ehdsDatasetsRoot() . '/DS1/data.txt'), 'hard link, not a copy');
    $dsFile = array_values(array_filter($GLOBALS['filesCol']->docs, fn($f) => $f['path'] === 'RES1/__PROJ1/ehds/DS1/data.txt'))[0];
    $dsFileFull = getGSFile_fromId($dsFile['_id']);
    ok(($dsFileFull['ehds_dataset'] ?? '') === 'DS1' && $dsFileFull['data_type'] === 'id_list', 'dataset file registered with metadata');
    ok(ehdsAttachPermit($pid) === 1, 'attach idempotent');
    as_user('plain@x', 'RES1');
    throws(fn() => ehdsAttachPermit($pid), 'attach needs role', 'role');
    as_user('res@x');

    // ---- 6 gates on source data
    throws(fn() => ehdsAssertCanEgress($dsFileFull), 'source dataset cannot be downloaded', 'source datasets');
    throws(fn() => ehdsAssertCanView($dsFileFull), 'source dataset cannot be viewed', 'source datasets');
    throws(fn() => ehdsAssertCanMove($dsFileFull, 'RES1/__PROJ1/uploads'), 'source dataset cannot be moved', 'cannot be moved');
    $mock = ['_id' => 'mock_tool', 'infrastructure' => []];
    $rstudio = ['_id' => 'rstudio', 'infrastructure' => ['interactive' => true]];
    $other = ['_id' => 'other', 'infrastructure' => []];
    $interactiveUnlisted = ['_id' => 'jupyter', 'infrastructure' => ['interactive' => true]];
    ehdsAssertCanLaunch($mock, [$dsFileFull], '__PROJ1');
    ok(true, 'listed tool may launch in project');
    ehdsAssertCanLaunch($rstudio, [$dsFileFull], '__PROJ1');
    throws(fn() => ehdsAssertCanLaunch($other, [$dsFileFull], '__PROJ1'), 'unlisted tool denied when list set', 'not allowed');
    throws(fn() => ehdsAssertCanLaunch($interactiveUnlisted, [$dsFileFull], '__PROJ1'), 'unlisted interactive tool denied', 'not allowed');
    throws(fn() => ehdsAssertCanLaunch($mock, [$dsFileFull], '__PROJ2'), 'EHDS input into another project denied', 'project of their permit');
    throws(fn() => ehdsAssertCanLaunch($mock, [], '__PROJ1') || ehdsAssertCanLaunch($interactiveUnlisted, [], '__PROJ1'), 'controlled project: unlisted interactive denied');
    ehdsAssertCanLaunch($other, [], '__PROJ2');
    ok(true, 'uncontrolled project unaffected');
    as_user('a@b.org', 'RES1');
    $users['a@b.org'] = ['ehds-data-user'];
    ehdsAssertCanLaunch($mock, [$dsFileFull], '__PROJ1');
    ok(true, 'team member in permit may launch');
    as_user('stranger@x', 'RES1');
    $users['stranger@x'] = ['ehds-data-user'];
    throws(fn() => ehdsAssertCanLaunch($mock, [$dsFileFull], '__PROJ1'), 'non-listed user denied', 'authorised user');
    as_user('res@x');

    // ---- 7 output release
    $resPath = "$base/userdata/RES1/__PROJ1/run1/result.txt";
    mkdir(dirname($resPath), 0775, true);
    file_put_contents($resPath, "mean=3.2\n");
    $GLOBALS['filesCol']->insertOne(['_id' => 'R1', 'owner' => 'RES1', 'type' => 'file', 'project' => '__PROJ1', 'path' => 'RES1/__PROJ1/run1/result.txt', 'size' => 9]);
    $res = getGSFile_fromId('R1');
    throws(fn() => ehdsAssertCanEgress($res), 'result blocked before release', 'authorisation');
    throws(fn() => ehdsAssertCanView($res), 'result view blocked before release', 'authorisation');
    throws(fn() => ehdsRequestRelease(['R1'], ''), 'release needs statement', 'Describe');
    throws(fn() => ehdsRequestRelease([$dsFile['_id']], 'x'), 'dataset file cannot be released', 'cannot be released');
    $rid = ehdsRequestRelease(['R1'], 'aggregate means only');
    throws(fn() => ehdsAssertCanEgress($res), 'still blocked while pending', 'authorisation');
    throws(fn() => ehdsDecideRelease($rid, 'approve', '', true), 'researcher cannot review', 'role');
    as_user('hdab@x');
    throws(fn() => ehdsDecideRelease($rid, 'approve', '', false), 'reviewer must confirm non-personal', 'non-personal');
    throws(fn() => ehdsDecideRelease($rid, 'reject', '', false), 'rejection needs comment', 'justification');
    ehdsDecideRelease($rid, 'approve', 'fine', true);
    as_user('res@x');
    ehdsAssertCanEgress($res);
    ok(true, 'released file may be downloaded');
    file_put_contents($resPath, "mean=3.2 and one patient record\n");
    clearstatcache();
    throws(fn() => ehdsAssertCanEgress($res), 'file changed after approval blocked', 'authorisation');
    file_put_contents($resPath, "mean=3.2\n");
    touch($resPath, filemtime($resPath));
    clearstatcache();
    // same size and mtime as the approved version: allowed again (content hash is recorded for the HDAB)
    ehdsAssertCanEgress($res);
    ok(true, 'restoring the approved version works');

    // expired release
    $GLOBALS['ehdsOutputsCol']->docs[$rid]['releasedUntil'] = new UTCDateTime((time() - 10) * 1000);
    throws(fn() => ehdsAssertCanEgress($res), 'expired release blocked', 'authorisation');
    $GLOBALS['ehdsOutputsCol']->docs[$rid]['releasedUntil'] = new UTCDateTime((time() + 1000) * 1000);

    // directories and unregistered files
    throws(fn() => ehdsAssertCanEgress(['_id' => 'D1', 'type' => 'dir', 'project' => '__PROJ1', 'owner' => 'RES1']), 'directories blocked', 'directories');
    throws(fn() => ehdsAssertCanReadPath("$base/userdata/RES1/__PROJ1/run1/x.log"), 'unregistered file in controlled project blocked', 'HDAB');
    ehdsAssertCanReadPath("$base/userdata/RES1/__PROJ2/run1/x.log");
    ok(true, 'unregistered file in other project unaffected');

    // ---- 8 moves
    ehdsAssertCanMove($res, 'RES1/__PROJ1/other_dir');
    ok(true, 'move within project allowed');
    throws(fn() => ehdsAssertCanMove($res, 'RES1/__PROJ2/uploads'), 'move out of project blocked', 'cannot leave');

    // ---- 9 non-EHDS file untouched
    $GLOBALS['filesCol']->insertOne(['_id' => 'N1', 'owner' => 'RES1', 'type' => 'file', 'project' => '__PROJ2', 'path' => 'RES1/__PROJ2/a.txt']);
    $n1 = getGSFile_fromId('N1');
    ehdsAssertCanEgress($n1);
    ehdsAssertCanView($n1);
    ehdsAssertCanMove($n1, 'RES1/__PROJ1/x');
    ok(true, 'normal project files unaffected');

    // ---- 10 revoke
    as_user('res@x');
    throws(fn() => ehdsRevokePermit($pid, 'r'), 'researcher cannot revoke', 'role');
    as_user('hdab@x');
    throws(fn() => ehdsRevokePermit($pid, ''), 'revoke needs reason', 'reason');
    ehdsRevokePermit($pid, 'misuse');
    as_user('res@x');
    ok(!file_exists($link), 'link removed on revoke');
    ok(!$GLOBALS['filesCol']->findOne(['_id' => $dsFile['_id']]), 'registry entry removed on revoke');
    ok(is_file(ehdsDatasetsRoot() . '/DS1/data.txt'), 'dataset itself kept');
    ok($GLOBALS['ehdsOutputsCol']->docs[$rid]['status'] === 'void', 'releases voided');
    ok(ehdsIsControlledProject('__PROJ1', 'RES1'), 'project stays controlled after revoke');
    throws(fn() => ehdsAssertCanEgress($res), 'download blocked after revoke', 'permit');
    throws(fn() => ehdsAssertCanLaunch($mock, [], '__PROJ1'), 'launch blocked after revoke', 'not active');

    // ---- 11 expiry
    mkdir("$base/userdata/RES1/__PROJ2/ehds/DS1", 0775, true);
    $GLOBALS['ehdsPermitsCol']->insertOne(['_id' => 'PX', 'projectCode' => '__PROJ2', 'ownerInternalId' => 'RES1', 'status' => 'approved', 'validTo' => new UTCDateTime((time() - 100) * 1000), 'validFrom' => new UTCDateTime((time() - 1000) * 1000), 'authorisedUsers' => ['res@x'], 'datasetIds' => ['DS1']]);
    as_user('system@x');
    $users['system@x'] = [];
    ok(ehdsExpirePermits() === 1 && ehdsGetPermit('PX')['status'] === 'expired', 'expiry job expires permit');

    // ---- 12 audit
    $events = array_column($GLOBALS['ehdsAuditCol']->docs, 'event');
    foreach (['dataset.approve', 'permit.requested', 'permit.approve', 'permit.attached', 'release.requested', 'release.approve', 'egress.allowed', 'egress.denied', 'job.launch', 'permit.revoked', 'permit.expired'] as $e) {
        ok(in_array($e, $events, true), "audit has $e");
    }

    echo "$n checks, $fail failed\n";
    exec('rm -rf ' . escapeshellarg($base));
    exit($fail ? 1 : 0);
}
