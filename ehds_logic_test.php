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

    define('EHDS_TESTING', true);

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
                            case '$exists':
                                if (($v !== null) !== (bool) $arg) return false;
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
    foreach (['ehdsDatasetsCol', 'ehdsPermitsCol', 'ehdsOutputsCol', 'ehdsAuditCol', 'filesCol', 'filesMetaCol', 'dataTypesCol', 'fileFormatsCol', 'toolsCol', 'ehdsContextsCol'] as $c) {
        $GLOBALS[$c] = new MemCol();
    }
    $GLOBALS['dataTypesCol']->insertOne(['_id' => 'id_list']);
    $GLOBALS['dataTypesCol']->insertOne(['_id' => 'sequence_data']);
    $GLOBALS['fileFormatsCol']->insertOne(['_id' => 'TXT']);
    $GLOBALS['fileFormatsCol']->insertOne(['_id' => 'CSV']);
    $GLOBALS['toolsCol']->insertOne(['_id' => 'mock_tool', 'name' => 'Mock tool', 'status' => 1]);
    $GLOBALS['toolsCol']->insertOne(['_id' => 'rstudio', 'name' => 'RStudio', 'status' => 1, 'infrastructure' => ['interactive' => true]]);
    $GLOBALS['toolsCol']->insertOne(['_id' => 'old_tool', 'name' => 'Old', 'status' => 0]);

    $perms = [];
    foreach (json_decode(file_get_contents(dirname($public, 3) . '/mongodb/init_documents/role_permissions.json'), true) as $r) {
        $perms[$r['_id']] = $r['permissions'];
    }
    $users = ['holder@x' => ['ehds-data-holder'], 'hdab@x' => ['ehds-hdab'], 'res@x' => ['ehds-data-user'], 'plain@x' => ['user'], 'inv@x.org' => ['ehds-data-user'], 'out@x' => ['ehds-data-user']];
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
    $GLOBALS['userDocs'] = [];
    $GLOBALS['modifiedUsers'] = [];
    function getUserById($id)
    {
        $GLOBALS['userDocs'][$id] ??= ['dataDir' => "HOMEDIR-$id", 'activeProject' => "HOMEPROJ-$id"];
        return new class($id) {
            function __construct(private string $id) {}
            function getInstitution()
            {
                return 'Org';
            }
            function get_id() { return $this->id; }
            function getDataDir() { return $GLOBALS['userDocs'][$this->id]['dataDir']; }
            function getActiveProject() { return $GLOBALS['userDocs'][$this->id]['activeProject']; }
            function setDataDir($v) { $GLOBALS['userDocs'][$this->id]['dataDir'] = $v; }
            function setActiveProject($v) { $GLOBALS['userDocs'][$this->id]['activeProject'] = $v; }
        };
    }
    function modifyUser($login, array $attrs)
    {
        $GLOBALS['modifiedUsers'][] = [$login, $attrs];
        $GLOBALS['userDocs'][$login] = $attrs + ($GLOBALS['userDocs'][$login] ?? []);
    }
    function createLabel_proj()
    {
        static $i = 0;
        return '__PROJNEW' . (++$i);
    }
    $GLOBALS['workspaces'] = [];
    function setUserWorkSpace($code, $owner, $data, $sample)
    {
        $GLOBALS['workspaces'][] = ['code' => $code, 'owner' => $owner, 'session' => $_SESSION['internalUserId'] ?? null, 'data' => $data, 'sample' => $sample];
        return "PDIR-$code";
    }
    function addMetadataToFile($id, $meta) {}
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

    // Fake single-file upload (EHDS_TESTING makes the library rename instead of move_uploaded_file)
    function fakeUpload($name, $content = "x\n")
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ehdsup');
        file_put_contents($tmp, $content);
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($content)];
    }
    function fakeDocs()
    {
        return ['protocol' => fakeUpload('protocol.pdf', 'protocol'), 'ethics' => fakeUpload('ethics.docx', 'ethics')];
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
    throws(fn() => ehdsHolderUpload(['title' => 'T'], []), 'holder: data type required', 'data type');
    throws(fn() => ehdsHolderUpload(['title' => 'T', 'data_type' => 'free text'], []), 'holder: unknown data type refused', 'data type');
    throws(fn() => ehdsHolderUpload(['title' => 'T', 'data_type' => 'id_list', 'format' => 'XYZ'], []), 'holder: unknown format refused', 'format');
    throws(fn() => ehdsHolderUpload(['title' => 'T', 'data_type' => 'id_list'], []), 'holder: files required', 'at least one file');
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
    $pid = ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => ['DS1'], 'purpose' => 'study', 'team' => 'a@b.org, nonsense'], fakeDocs());
    ok(ehdsGetPermit($pid)['authorisedUsers'] === ['res@x', 'a@b.org'], 'team parsed, PI first');
    $docs = ehdsGetPermit($pid)['documents'];
    ok(count($docs) === 2 && is_file(ehdsRoot() . '/applications/' . $pid . '/protocol.pdf') && is_file(ehdsRoot() . '/applications/' . $pid . '/ethics.docx'), 'application documents stored');
    ok($docs[0]['sha256'] === hash('sha256', 'protocol'), 'document hash recorded');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P2ID', 'dataset_ids' => ['DS1'], 'purpose' => 'z'], []), 'documents required', 'Attach exactly one');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P2ID', 'dataset_ids' => ['DS1'], 'purpose' => 'z'], ['protocol' => fakeUpload('p.exe'), 'ethics' => fakeUpload('e.pdf')]), 'document type checked', 'allowed file types');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P2ID', 'dataset_ids' => ['DS1'], 'purpose' => 'z'], ['protocol' => fakeUpload('p.pdf')]), 'ethics file needed unless waived', 'Attach exactly one');
    throws(fn() => ehdsRequestPermit(['project_id' => 'P2ID', 'dataset_ids' => ['DS1'], 'purpose' => 'z', 'ethics_not_required' => '1', 'ethics_reason' => ' '], ['protocol' => fakeUpload('p.pdf')]), 'waiver needs a reason', 'Explain why');
    $pidW = ehdsRequestPermit(['project_id' => 'P2ID', 'dataset_ids' => ['DS1'], 'purpose' => 'z', 'ethics_not_required' => '1', 'ethics_reason' => 'Anonymous registry data, no ethics review under national law'], ['protocol' => fakeUpload('p.pdf')]);
    $pw = ehdsGetPermit($pidW);
    ok(count($pw['documents']) === 1 && strpos($pw['ethicsNotRequired'], 'Anonymous') === 0, 'ethics waiver stored with its reason');
    $GLOBALS['ehdsPermitsCol']->deleteOne(['_id' => $pidW]);
    throws(fn() => ehdsRequestPermit(['project_id' => 'P1ID', 'dataset_ids' => ['DS1'], 'purpose' => 'again'], fakeDocs()), 'one open permit per project', 'already');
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

    // researcher-imported files: free while unchanged, controlled once modified
    $impPath = "$base/userdata/RES1/__PROJ1/dict/icd.csv";
    mkdir(dirname($impPath), 0775, true);
    file_put_contents($impPath, "code,label\nI10,Hypertension\n");
    $GLOBALS['filesCol']->insertOne(['_id' => 'I1', 'owner' => 'RES1', 'type' => 'file', 'project' => '__PROJ1', 'path' => 'RES1/__PROJ1/dict/icd.csv', 'size' => filesize($impPath)]);
    ehdsRecordImport('I1');
    $imp = getGSFile_fromId('I1');
    ok(!empty($imp['ehds_import']['sha256']), 'import recorded with a hash');
    ehdsAssertCanEgress($imp);
    ehdsAssertCanView($imp);
    ok(ehdsImportUnchanged($imp), 'unchanged import is free to download and view');
    file_put_contents($impPath, "code,label\nI10,Hypertension\nP1,Patient record 42\n");
    clearstatcache();
    throws(fn() => ehdsAssertCanEgress($imp), 'modified import needs release', 'authorisation');
    // same size and mtime but different content: the hash still catches it
    $orig = "code,label\nI10,Hypertension\n";
    $altered = str_replace('Hypertension', 'Hypertensiox', $orig);
    file_put_contents($impPath, $orig);
    clearstatcache();
    $GLOBALS['filesCol']->docs['I1']['ehds_import']['size'] = strlen($orig);
    $GLOBALS['filesCol']->docs['I1']['ehds_import']['mtime'] = filemtime($impPath);
    $GLOBALS['filesCol']->docs['I1']['ehds_import']['sha256'] = hash('sha256', $orig);
    $mt = filemtime($impPath);
    file_put_contents($impPath, $altered);
    touch($impPath, $mt);
    clearstatcache();
    throws(fn() => ehdsAssertCanEgress(getGSFile_fromId('I1')), 'same size and mtime but altered content is caught', 'authorisation');
    file_put_contents($impPath, $orig);
    touch($impPath, $mt);
    clearstatcache();
    ehdsAssertCanEgress(getGSFile_fromId('I1'));
    ok(true, 'restoring the exact imported content frees it again');
    as_user('hdab@x');
    $listed = ehdsListImports();
    ok(count($listed) === 1 && $listed[0]['unchanged'] === true, 'HDAB lists the import and its state');
    as_user('res@x');
    $GLOBALS['filesCol']->insertOne(['_id' => 'DIR1', 'owner' => 'RES1', 'type' => 'dir', 'project' => '__PROJ1', 'path' => 'RES1/__PROJ1/dict']);
    ehdsRecordImport('DIR1');
    ok(empty($GLOBALS['filesCol']->docs['DIR1']['ehds_import']), 'directories are not recorded as imports');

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


    // ---- 13 variable classification and HDAB treatment
    $csv = "patient_id,name,age,postcode,diagnosis\n"
        . "P1,Anna Puig,34,07001,J45\nP2,Joan Mas,37,07002,J45\nP3,Maria Roca,31,07001,E11\n"
        . "P4,Pere Ferrer,62,07800,I10\nP5,Laura Vidal,67,07800,I10\nP6,Toni Serra,64,07801,E11\n";
    $mkStaged = function ($id, $state = 'staged') use ($csv) {
        mkdir(ehdsStagingRoot() . "/$id", 0770, true);
        file_put_contents(ehdsStagingRoot() . "/$id/cohort.csv", $csv);
        file_put_contents(ehdsStagingRoot() . "/$id/readme.pdf", "pdf");
        $GLOBALS['ehdsDatasetsCol']->insertOne(['_id' => $id, 'title' => "Cohort $id", 'description' => '', 'holderOrg' => 'Hosp', 'holderUserId' => 'holder@x', 'dataType' => 'id_list', 'format' => 'CSV', 'state' => $state, 'files' => [
            ['name' => 'cohort.csv', 'size' => strlen($csv), 'sha256' => hash('sha256', $csv)],
            ['name' => 'readme.pdf', 'size' => 3, 'sha256' => hash('sha256', 'pdf')],
        ]]);
    };
    $mkStaged('DS2');

    as_user('holder@x');
    ok(array_keys(ehdsDatasetTables(ehdsGetDataset('DS2'))) === ['cohort.csv'], 'only tabular files are classified');
    ok(count(ehdsUnclassified(ehdsGetDataset('DS2'))) === 5, 'five columns unclassified');
    throws(fn() => ehdsClassifyDataset('DS2', ['class' => ['cohort.csv' => ['patient_id' => 'direct_identifier']]]), 'every column needs a class', 'Choose a class');
    as_user('res@x');
    throws(fn() => ehdsClassifyDataset('DS2', []), 'researcher cannot classify', 'role');
    as_user('holder@x');
    $classes = ['patient_id' => 'direct_identifier', 'name' => 'direct_identifier', 'age' => 'quasi_identifier', 'postcode' => 'quasi_identifier', 'diagnosis' => 'special_category'];
    throws(fn() => ehdsClassifyDataset('DS2', ['class' => ['cohort.csv' => array_merge($classes, ['age' => 'bogus'])]]), 'invalid class refused', 'Choose a class');
    ehdsClassifyDataset('DS2', ['class' => ['cohort.csv' => $classes], 'note' => ['cohort.csv' => ['diagnosis' => 'ICD-10']]]);
    ok(ehdsUnclassified(ehdsGetDataset('DS2')) === [], 'dataset fully classified');
    ok(ehdsVariableMap(ehdsGetDataset('DS2'))['cohort.csv']['diagnosis'] === ['class' => 'special_category', 'note' => 'ICD-10'], 'classification stored with note');
    $DS2 = ehdsGetDataset('DS2');
    ok(strpos(ehdsDatasetSummary($DS2), '2 direct identifiers, 2 quasi-identifiers, 1 special-category') !== false, 'researcher summary counts');

    // another holder cannot touch it
    $users['holder2@x'] = ['ehds-data-holder'];
    as_user('holder2@x');
    throws(fn() => ehdsClassifyDataset('DS2', ['class' => ['cohort.csv' => $classes]]), 'other holder cannot classify', 'not found');

    // unclassified dataset cannot be approved
    $mkStaged('DS3');
    as_user('hdab@x');
    throws(fn() => ehdsDecideDataset('DS3', 'approve', '', 'k-anonymised'), 'approval blocked while unclassified', 'not classified');
    throws(fn() => ehdsTreatDataset('DS3', [], false), 'treatment blocked while unclassified', 'not classified');

    // return to holder
    throws(fn() => ehdsDecideDataset('DS3', 'return', '', ''), 'return needs a note', 'Explain');
    ehdsDecideDataset('DS3', 'return', 'drop names', '', ['treat' => ['cohort.csv' => ['name' => 'drop']]]);
    $DS3 = ehdsGetDataset('DS3');
    ok($DS3['state'] === 'returned' && $DS3['requiredTreatments']['cohort.csv']['name']['method'] === 'drop', 'returned with required treatments');
    as_user('holder@x');
    ehdsClassifyDataset('DS3', ['class' => ['cohort.csv' => $classes]]);
    ok(ehdsGetDataset('DS3')['state'] === 'returned', 'holder can classify a returned dataset');
    ehdsRemoveDatasetFile('DS3', 'cohort.csv');
    ok(!file_exists(ehdsStagingRoot() . '/DS3/cohort.csv') && count(ehdsGetDataset('DS3')['files']) === 1, 'holder removed a file');
    ok(array_values(array_filter((array) ehdsGetDataset('DS3')['variables'], fn($v) => $v['file'] === 'cohort.csv')) === [], 'its variables removed');
    file_put_contents(ehdsStagingRoot() . '/DS3/cohort.csv', $csv);
    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => 'DS3'], ['$set' => ['files' => [['name' => 'cohort.csv', 'size' => 1, 'sha256' => 'x'], ['name' => 'readme.pdf', 'size' => 3, 'sha256' => 'y']]]]);
    throws(fn() => ehdsResubmitDataset('DS3'), 'resubmit needs classification of the new file', 'not classified');
    ehdsClassifyDataset('DS3', ['class' => ['cohort.csv' => $classes]]);
    ehdsResubmitDataset('DS3');
    ok(ehdsGetDataset('DS3')['state'] === 'staged', 'resubmitted to the HDAB');
    as_user('res@x');
    throws(fn() => ehdsRemoveDatasetFile('DS3', 'cohort.csv'), 'researcher cannot remove files', 'role');

    // HDAB treats the dataset itself
    as_user('hdab@x');
    $before = hash('sha256', $csv);
    throws(fn() => ehdsTreatDataset('DS2', ['treat' => ['cohort.csv' => ['name' => 'drop']]], false), 'direct identifiers must be treated', 'Direct identifiers');
    $treat = ['treat' => ['cohort.csv' => ['patient_id' => 'pseudonymise', 'name' => 'drop', 'age' => 'generalise_number', 'postcode' => 'truncate']],
              'param' => ['cohort.csv' => ['age' => '20', 'postcode' => '3']]];
    throws(fn() => ehdsTreatDataset('DS2', ['treat' => ['nope.csv' => ['x' => 'drop']]], false), 'unknown file refused', 'Unknown file');
    throws(fn() => ehdsTreatDataset('DS2', ['treat' => ['cohort.csv' => ['nope' => 'drop']]], false), 'unknown column refused', 'Unknown column');
    $badParam = $treat;
    $badParam['param']['cohort.csv']['age'] = '0';
    throws(fn() => ehdsTreatDataset('DS2', $badParam, false), 'bad parameter refused', 'positive');
    $arrParam = $treat;
    $arrParam['param']['cohort.csv']['age'] = ['20'];
    throws(fn() => ehdsTreatDataset('DS2', $arrParam, false), 'array parameter refused', 'positive');
    $prev = ehdsTreatDataset('DS2', $treat, false);
    ok($prev['cohort.csv']['kBefore']['k'] === 1 && $prev['cohort.csv']['kAfter']['k'] === 3, 'preview reports k 1 -> 3 (' . json_encode($prev['cohort.csv']['kAfter']) . ')');
    ok(ehdsGetDataset('DS2')['state'] === 'staged' && !file_exists(ehdsDatasetsRoot() . '/DS2'), 'preview changes nothing');
    as_user('res@x');
    throws(fn() => ehdsTreatDataset('DS2', $treat, true), 'researcher cannot treat', 'role');
    as_user('hdab@x');
    $rep = ehdsTreatDataset('DS2', $treat, true, 'treated for study X');
    $out = file_get_contents(ehdsDatasetsRoot() . '/DS2/cohort.csv');
    ok(strpos($out, 'Anna') === false && strpos($out, 'name') === false, 'names removed from the published copy');
    ok(strpos($out, 'P1,') === false && preg_match('/^P[0-9a-f]{16},/m', $out) === 1, 'ids pseudonymised');
    ok(strpos($out, '30-49') === false && strpos($out, '20-39') !== false, 'ages generalised');
    ok(is_file(ehdsDatasetsRoot() . '/DS2/readme.pdf'), 'non-tabular file copied');
    ok(hash('sha256', file_get_contents(ehdsRoot() . '/originals/DS2/cohort.csv')) === $before, 'original kept unchanged in the restricted folder');
    ok(!file_exists(ehdsStagingRoot() . '/DS2'), 'staging emptied');
    ok((fileperms(ehdsRoot() . '/originals') & 0777) === 0700, 'originals folder is private');
    ok((fileperms(ehdsDatasetsRoot() . '/DS2/cohort.csv') & 0777) === 0444, 'published copy read-only');
    $DS2 = ehdsGetDataset('DS2');
    ok($DS2['state'] === 'available' && $DS2['files'][0]['sha256'] === hash('sha256', $out), 'dataset available with the hash of the treated file');
    ok($DS2['originalFiles'][0]['sha256'] === $before, 'original hash kept as provenance');
    ok(strpos($DS2['preparation'], 'name removed') !== false && strpos($DS2['preparation'], 'Treated by the HDAB') === 0, 'preparation text generated');
    ok(is_file(ehdsRoot() . '/keys/master.key') && (fileperms(ehdsRoot() . '/keys/master.key') & 0777) === 0600, 'pseudonymisation key is private');
    ok(ehdsPseudonymKey('DS2') !== ehdsPseudonymKey('DS9') && ehdsPseudonymKey('DS2') === ehdsPseudonymKey('DS2'), 'key is per dataset and stable');
    throws(fn() => ehdsTreatDataset('DS2', $treat, true), 'cannot treat twice', 'not awaiting');
    $auditEvents = array_column($GLOBALS['ehdsAuditCol']->docs, 'event');
    foreach (['dataset.classified', 'dataset.return', 'dataset.file_removed', 'dataset.resubmitted', 'dataset.treated'] as $e) {
        ok(in_array($e, $auditEvents, true), "audit has $e");
    }
    $treatedAudit = array_values(array_filter($GLOBALS['ehdsAuditCol']->docs, fn($a) => $a['event'] === 'dataset.treated'))[0];
    ok($treatedAudit['context']['inputSha256']['cohort.csv'] === $before && $treatedAudit['context']['outputSha256']['cohort.csv'] === hash('sha256', $out), 'treatment audit has input and output hashes');

    // HDAB can also approve a classified dataset as is
    ehdsDecideDataset('DS3', 'approve', 'fine', 'already pseudonymised by the holder');
    ok(ehdsGetDataset('DS3')['state'] === 'available', 'classified dataset can be approved as is');

    // ---- 14 holder page fragment renders (new dataset in staging, returned dataset)
    if (!function_exists('formatSize')) {
        function formatSize($b) { return $b . ' B'; }
    }
    as_user('holder@x');
    $mkStaged('DS4');
    $mkStaged('DS5', 'returned');
    ehdsClassifyDataset('DS4', ['class' => ['cohort.csv' => $classes]]);
    $GLOBALS['ehdsDatasetsCol']->updateOne(['_id' => 'DS5'], ['$set' => ['decisionNote' => 'drop the names', 'requiredTreatments' => ['cohort.csv' => ['name' => ['method' => 'drop', 'param' => null]]]]]);
    $ehdsDatasets = ehdsListDatasets(['holderUserId' => 'holder@x']);
    $stateLabels = ['staged' => 'Awaiting HDAB review', 'returned' => 'Returned by the HDAB', 'available' => 'Available'];
    $_SESSION['ehds_csrf'] = 'tok';
    ob_start();
    $prevLevel = error_reporting(E_ALL);
    require "$public/ehds/holder_variables.inc.php";
    error_reporting($prevLevel);
    $html = ob_get_clean();
    ok(strpos($html, 'Returned by the HDAB') !== false && strpos($html, 'name removed') !== false && strpos($html, 'drop the names') !== false, 'returned dataset shows the HDAB note and required treatments');
    ok(substr_count($html, 'name="class[cohort.csv][') === 10, 'one class selector per column (5 columns x 2 datasets)');
    ok(strpos($html, 'value="dataset_resubmit"') !== false && substr_count($html, 'value="dataset_resubmit"') === 1, 'resubmit only for the returned dataset');
    ok(strpos($html, 'value="direct_identifier" selected') !== false, 'saved classification preselected');
    ok(strpos($html, '5 not classified') !== false && strpos($html, 'classified</span>') !== false, 'classification status labels');
    ok(strpos($html, '<script') === false && strpos($html, 'Warning') === false, 'no warnings or scripts in the fragment');

    // ---- 15 HDAB dataset review block renders
    $src = file_get_contents("$public/ehds/hdab.php");
    $a = strpos($src, "<?php if (\$canDatasets && \$ehdsView === 'datasets'): ?>");
    $b = strpos($src, "<?php if (\$canPermits && \$ehdsView === 'permits'): ?>");
    ok($a !== false && $b !== false && $a < $b, 'found the HDAB dataset block');
    as_user('hdab@x');
    $mkStaged('DS6');
    as_user('holder@x');
    ehdsClassifyDataset('DS6', ['class' => ['cohort.csv' => $classes]]);
    $mkStaged('DS7');
    as_user('hdab@x');
    $canDatasets = true;
    $ehdsView = 'datasets';
    $staged = [ehdsGetDataset('DS6'), ehdsGetDataset('DS7')];
    $csrf = 'tok';
    ob_start();
    eval('?>' . substr($src, $a, $b - $a));
    $html = ob_get_clean();
    ok(substr_count($html, 'name="treat[cohort.csv][') === 10, 'a treatment selector per column for both datasets');
    ok(substr_count($html, 'value="direct_identifier"') === 0 && substr_count($html, 'Direct identifier') >= 4, 'holder classes shown');
    ok(strpos($html, 'has not classified 5 variable(s)') !== false, 'warning for the unclassified dataset');
    ok(substr_count($html, 'value="drop" selected') === 2, 'drop suggested for the two direct identifiers of the classified dataset');
    foreach (['preview', 'treat', 'return', 'approve', 'reject'] as $btn) {
        ok(strpos($html, 'name="decision" value="' . $btn . '"') !== false, "button $btn present");
    }
    ok(strpos($html, 'Warning') === false && strpos($html, 'Notice') === false, 'no PHP warnings in the block');

    // ---- 16 shared research projects: PI and investigators work in one project owned by a permit account
    $avail = ehdsListDatasets(['state' => 'available'])[0]['_id'];
    as_user('res@x');
    throws(fn() => ehdsRequestPermit(['dataset_ids' => [$avail], 'purpose' => 'x', 'ethics_not_required' => 1, 'ethics_reason' => 'r'], ['protocol' => fakeUpload('p.pdf')]), 'project name required', 'name');
    $sid = ehdsRequestPermit(['project_name' => 'Cohort X', 'project_description' => 'desc', 'dataset_ids' => [$avail], 'purpose' => 'study', 'team' => 'inv@x.org, bad-mail'], fakeDocs());
    $sp = ehdsGetPermit($sid);
    ok(ehdsIsSharedPermit($sp) && strpos($sp['projectOwnerId'], 'EHDSPRJ') === 0, 'shared permit gets its own owner account');
    ok($sp['ownerInternalId'] === $sp['projectOwnerId'] && $sp['principalInvestigator'] === 'res@x', 'permit owned by the project account, PI is the applicant');
    ok($sp['authorisedUsers'] === ['res@x', 'inv@x.org'], 'team = PI + valid e-mails ' . json_encode($sp['authorisedUsers']));
    ok(count($GLOBALS['workspaces']) === 0, 'no workspace is created before approval');
    as_user('hdab@x');
    ehdsDecidePermit($sid, 'approve', ['valid_to' => date('Y-m-d', strtotime('+1 year')), 'allowed_tools' => ['mock_tool']]);
    $sp = ehdsGetPermit($sid);
    ok(count($GLOBALS['workspaces']) === 1 && $GLOBALS['workspaces'][0]['owner'] === $sp['projectOwnerId'] && $GLOBALS['workspaces'][0]['session'] === $sp['projectOwnerId'] && $GLOBALS['workspaces'][0]['sample'] === '', 'project created for the owner account without sample data');
    ok($_SESSION['internalUserId'] === 'OTHER' && ($sp['projectDirId'] ?? '') === 'PDIR-' . $sp['projectCode'], 'approver identity restored, project dir recorded');
    ok(ehdsIsControlledProject($sp['projectCode'], $sp['projectOwnerId']), 'shared project is controlled');

    // outsiders cannot enter, members can
    as_user('out@x', 'OUT1');
    throws(fn() => ehdsEnterProject($sid), 'non-member cannot enter', 'not found');
    as_user('inv@x.org', 'INV1');
    ehdsEnterProject($sid);
    ok($_SESSION['internalUserId'] === $sp['projectOwnerId'] && ehdsContextRole() === 'investigator', 'investigator works as the project owner');
    ok(($GLOBALS['ehdsContextsCol']->findOne(['_id' => 'inv@x.org'])['home']['dataDir'] ?? '') === 'HOMEDIR-inv@x.org', 'own workspace remembered on the server');
    ok($GLOBALS['userDocs']['inv@x.org']['dataDir'] === $sp['projectDirId'] && $GLOBALS['userDocs']['inv@x.org']['activeProject'] === $sp['projectCode'], 'active project is the shared one');
    $last = end($GLOBALS['ehdsAuditCol']->docs);
    ok($last['event'] === 'project.entered' && $last['actor'] === 'inv@x.org' && $last['actorInternalId'] === 'INV1', 'audit names the person, not the owner account');
    ehdsAudit('probe');
    $probe = end($GLOBALS['ehdsAuditCol']->docs);
    ok($probe['actor'] === 'inv@x.org' && $probe['project'] === $sp['projectCode'] && $probe['role'] === 'investigator', 'every audit entry inside the project carries person, project and role');

    // roles inside the project
    throws(fn() => ehdsAttachPermit($sid), 'investigator cannot open datasets in the project', 'principal investigator');
    throws(fn() => ehdsGuardProjectManagement('edit', $sp['projectDirId']), 'investigator cannot edit project', 'principal investigator');
    throws(fn() => ehdsGuardProjectManagement('new', null), 'no new projects inside', 'cannot be created');
    throws(fn() => ehdsGuardProjectManagement('delete', $sp['projectDirId']), 'no deleting inside', 'cannot be created');

    // investigator generates a result and asks for its release
    $outFile = ehdsUserDataRoot() . "/{$sp['projectOwnerId']}/{$sp['projectCode']}/run1/out.txt";
    mkdir(dirname($outFile), 0775, true);
    file_put_contents($outFile, "n=12\n");
    $GLOBALS['filesCol']->insertOne(['_id' => 'SR1', 'owner' => $sp['projectOwnerId'], 'type' => 'file', 'project' => $sp['projectCode'], 'path' => "{$sp['projectOwnerId']}/{$sp['projectCode']}/run1/out.txt", 'size' => 5]);
    throws(fn() => ehdsAssertCanEgress(getGSFile_fromId('SR1')), 'result blocked until released', 'authorisation');
    $srid = ehdsRequestRelease(['SR1'], 'counts only');
    $req = ehdsGetRelease($srid);
    ok($req['requestedBy'] === 'inv@x.org' && $req['permitId'] === $sid && $req['ownerInternalId'] === $sp['projectOwnerId'], 'release requested by the investigator for the shared permit');
    as_user('hdab@x');
    ehdsDecideRelease($srid, 'approve', 'ok', true);
    as_user('inv@x.org', 'INV1');
    ehdsEnterProject($sid);
    ehdsAssertCanEgress(getGSFile_fromId('SR1'));
    ok(true, 'any member can download an approved release');

    // PI: sees the project, edits it
    as_user('res@x', 'RES1');
    ehdsEnterProject($sid);
    ok(ehdsContextRole() === 'pi', 'applicant is principal investigator');
    ehdsGuardProjectManagement('edit', $sp['projectDirId']);
    throws(fn() => ehdsGuardProjectManagement('edit', 'SOMEOTHERDIR'), 'PI cannot edit other projects from inside', 'principal investigator');
    ok(true, 'PI can edit the shared project');

    // leaving restores the person's own workspace
    ehdsLeaveProject();
    ok($_SESSION['internalUserId'] === 'RES1' && ehdsContext() === null, 'leaving restores the own account');
    ok($GLOBALS['userDocs']['res@x']['dataDir'] === 'HOMEDIR-res@x' && $GLOBALS['userDocs']['res@x']['activeProject'] === 'HOMEPROJ-res@x', 'own selected project restored');
    ok($GLOBALS['ehdsContextsCol']->findOne(['_id' => 'res@x']) === null, 'server-side context removed');

    // a session that ended inside the project is cleaned at the next login
    as_user('inv@x.org', 'INV1');
    ehdsEnterProject($sid);
    $_SESSION = ['userId' => 'inv@x.org', 'internalUserId' => 'INV1'];   // new session after login
    ehdsResetContextAtLogin();
    ok($GLOBALS['userDocs']['inv@x.org']['dataDir'] === 'HOMEDIR-inv@x.org' && !isset($_SESSION['ehds_ctx']), 'login restores the own workspace');

    // the membership or the permit ending throws the person out
    as_user('inv@x.org', 'INV1');
    ehdsEnterProject($sid);
    $GLOBALS['ehdsPermitsCol']->docs[$sid]['authorisedUsers'] = ['res@x'];
    ehdsApplyContext();
    ok($_SESSION['internalUserId'] === 'INV1' && ehdsContext() === null, 'removed member is sent back to own workspace');
    $GLOBALS['ehdsPermitsCol']->docs[$sid]['authorisedUsers'] = ['res@x', 'inv@x.org'];
    ehdsEnterProject($sid);
    as_user('hdab@x');
    ehdsRevokePermit($sid, 'misuse');
    $_SESSION = ['userId' => 'inv@x.org', 'internalUserId' => $sp['projectOwnerId'], 'ehds_home_internal' => 'INV1', 'ehds_ctx' => ['permitId' => $sid, 'projectCode' => $sp['projectCode'], 'projectName' => 'Cohort X', 'ownerInternalId' => $sp['projectOwnerId'], 'role' => 'investigator']];
    ehdsApplyContext();
    ok($_SESSION['internalUserId'] === 'INV1' && ehdsContext() === null, 'revoked permit sends everyone back');
    as_user('inv@x.org', 'INV1');
    throws(fn() => ehdsEnterProject($sid), 'revoked project cannot be entered', 'not active');

    // two permits, two isolated projects: a member of one cannot enter the other
    as_user('res@x', 'RES1');
    $sid2 = ehdsRequestPermit(['project_name' => 'Second', 'dataset_ids' => [$avail], 'purpose' => 'again'], fakeDocs());
    as_user('hdab@x');
    ehdsDecidePermit($sid2, 'approve', ['valid_to' => date('Y-m-d', strtotime('+1 year'))]);
    $sp2 = ehdsGetPermit($sid2);
    ok($sp2['projectOwnerId'] !== $sp['projectOwnerId'] && $sp2['projectCode'] !== $sp['projectCode'], 'every permit gets its own project and owner');
    as_user('inv@x.org', 'INV1');
    throws(fn() => ehdsEnterProject($sid2), 'investigator of one permit cannot enter another project', 'not found');

    // ---- 17 researcher page: permits table renders for PI, investigator and legacy permits
    $rsrc = file_get_contents("$public/ehds/researcher.php");
    $ra = strpos($rsrc, '<?php foreach ($permits as $p): ?>');
    $rb = strpos($rsrc, '<?php if (!$permits)');
    ok($ra !== false && $rb !== false && $ra < $rb, 'found the permits table block');
    $datasetTitles = [];
    $permits = [$GLOBALS['ehdsPermitsCol']->docs[$sid2], $GLOBALS['ehdsPermitsCol']->docs[$sid]];
    $permits[] = ['_id' => 'LEG', 'projectName' => 'Legacy', 'ownerInternalId' => 'RES1', 'principalInvestigator' => 'res@x', 'authorisedUsers' => ['res@x'], 'datasetIds' => [], 'status' => 'approved', 'validFrom' => new UTCDateTime((time() - 100) * 1000), 'validTo' => new UTCDateTime((time() + 1000) * 1000)];
    foreach ([['res@x', 'RES1', null], ['inv@x.org', 'INV1', null]] as [$who, $int, $c]) {
        as_user($who, $int);
        $myEmail = $who;
        $internalId = $int;
        $ctx = $c;
        ob_start();
        eval('?>' . substr($rsrc, $ra, $rb - $ra));
        $html = ob_get_clean();
        ok(strpos($html, 'Warning') === false && strpos($html, 'Notice') === false && strpos($html, 'Fatal') === false, "no PHP warnings for $who");
        if ($who === 'res@x') {
            ok(substr_count($html, 'value="project_enter"') === 1 && substr_count($html, 'value="permit_attach"') === 1, 'PI: enters the active shared project, attaches only the legacy permit while outside');
            ok(strpos($html, 'principal investigator') !== false && strpos($html, '(PI)') !== false, 'role and team shown');
        }
    }
    as_user('res@x', 'RES1');
    $myEmail = 'res@x';
    $internalId = 'RES1';
    $ctx = ['permitId' => $sid2, 'projectCode' => $sp2['projectCode'], 'projectName' => 'Second', 'ownerInternalId' => $sp2['projectOwnerId'], 'role' => 'pi'];
    ob_start();
    eval('?>' . substr($rsrc, $ra, $rb - $ra));
    $html = ob_get_clean();
    ok(strpos($html, 'value="permit_attach"') !== false, 'PI inside the project can open the datasets');

    echo "$n checks, $fail failed\n";
    exec('rm -rf ' . escapeshellarg($base));
    exit($fail ? 1 : 0);
}
