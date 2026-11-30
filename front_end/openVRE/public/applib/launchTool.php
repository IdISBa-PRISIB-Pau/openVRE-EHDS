<?php

require __DIR__ . "/../../config/bootstrap.php";

use OpenVRE\DataTransfer;
use OpenVRE\LoggerFactory;
use OpenVRE\NotFoundException;
use OpenVRE\Site;
use OpenVRE\Tooljob;

redirectOutside();

$logger = LoggerFactory::getLogger('Tool launcher');

$logger->info("Tool launcher started.");
$logger->debug("Tool: " . $_REQUEST['tool']);
$logger->debug("Project: " . $_REQUEST['project']);
$logger->debug("Tool arguments: ", $_REQUEST['arguments'] ?? []);
$logger->debug("Tool input files: ", $_REQUEST['input_files'] ?? []);
$logger->debug("Tool input files from public directory: ", $_REQUEST['input_files_public_dir'] ?? []);
$logger->debug("Execution: " . $_REQUEST['execution']);
$logger->debug("Description: " . $_REQUEST['description']);

$tool = getTool_fromId($_REQUEST['tool'], true);
$user = getUserById($_SESSION['userId']);

if (is_null($tool)) {
	$logger->error("Tool not found: " . $_REQUEST['tool']);
	throw new NotFoundException("Tool not found: " . $_REQUEST['tool']);
}

if (empty($_REQUEST['execution'])) {
	$logger->error("Execution is missing");
	throw new NotFoundException("Execution is missing");
}

if (empty($_REQUEST['project'])) {
	$logger->error("Project is missing");
	throw new NotFoundException("Project is missing");
}

if (empty($tool['infrastructure']['interactive']) && empty($_REQUEST['input_files']) && empty($_REQUEST['input_files_public_dir'])) {
	$logger->error("Input files are missing");
	throw new NotFoundException("Input files are missing");
}

$site = getSite($_REQUEST['site']);
$jobMeta  = new Tooljob($tool, $_REQUEST['description'], $_REQUEST['project'], $site, $_REQUEST['execution'], null, null, false);

$logger->debug("Tool job metadata: ", ['jobMeta' => $jobMeta]);

$filesId = array();
foreach ($_REQUEST['input_files'] as $input_file) {
	if (is_array($input_file)) {
		$filesId = array_merge($filesId, $input_file);
	} else {
		if ($input_file) {
			array_push($filesId, $input_file);
		}
	}
}

$filesId = array_unique($filesId);
$files = array();
foreach ($filesId as $fileId) {
	$file = getGSFile_fromId($fileId);

	if (is_null($file)) {
		$logger->error("File not found: " . $fileId);
		throw new NotFoundException("File not found: " . $fileId);
	}

	$files[$file['_id']] = $file;
	$associated_files = getAssociatedFiles_fromId($fileId);
	foreach ($associated_files as $assocId) {
		$assocFile = getGSFile_fromId($assocId);
		if (is_null($assocFile)) {
			$logger->error("Associated file " . $assocId . " not found");
			throw new NotFoundException("Associated file " . $assocId . " not found");
		}
		$files[$assocFile['_id']] = $assocFile;
	}
}

ehdsAssertCanLaunch($tool, $files, (string) $_REQUEST['project']);

$logger->debug("Input files with associated metadata: ", ['files' => $files]);

if (!empty($_REQUEST['arguments'])) {
	$jobMeta->setArguments($_REQUEST['arguments'], $tool);
}

$jobMeta->setInput_files($_REQUEST['input_files'], $tool, $files);

$logger->debug("Processed input files: ", ['input_files' => $jobMeta->input_files]);

foreach ($files as $fnId => $file) {
	$fn = getAttr_fromGSFileId($fnId, 'path');
	$rfn  = $GLOBALS['userDataDir'] . "/$fn";

	$fileType = getAttr_fromGSFileId($fnId, 'type');
	if ($fileType === 'dir') {
		$logger->info("Directory '" . basename($fn) . "' detected. Skipping file-specific checks");
		continue;
	}

	if (!is_file($rfn)) {
		$logger->info("File '" . basename($fn) . "' is not found or has size zero.");
	}
}

$files_pub = array();
if ($_REQUEST['input_files_public_dir']) {
	$files_pub = $jobMeta->createMetadata_from_Input_files_public($_REQUEST['input_files_public_dir'], $tool);
	$logger->debug("Input files public metadata: ", ['files_pub' => $files_pub]);
	if (!count($files_pub)) {
		redirect($GLOBALS['BASEURL'] . "workspace/");
	}

	$jobMeta->setInput_files_public($_REQUEST['input_files_public_dir'], $tool, $files_pub);
	$logger->debug("Processed input files public: ", ['input_files_public' => $jobMeta->input_files_pub]);
}

try {
	$jobMeta->createWorkingDir($user->getActiveProject());
} catch (Exception $e) {
	$logger->error("Cannot create working directory.");
	redirect($GLOBALS['BASEURL'] . "workspace/");
}

$logger->debug("Working directory created at: " . $jobMeta->executionDirectories->executionDir);

$dataLocations = [];
$doSync = !empty($_REQUEST['sync_files']);
$siteList = $_REQUEST['sites']['site_list'] ?? [];


$logger->debug("SYNC DEBUG - Starting sync check", [
	'doSync' => $doSync,
	'sync_files' => $_REQUEST['sync_files'] ?? null,
	'siteList' => $siteList,
	'isMareNostrum' => in_array(Site::MareNostrum, $siteList),
]);


if ($doSync) {
	if (in_array(Site::MareNostrum->value, $siteList)) {

		$logger->debug("SYNC DEBUG - MareNostrum selected", [
				'mareNostrumValue' => Site::MareNostrum->value,
			]);

		$dataMeta = new DataTransfer(
			$files,
			$tool,
			$jobMeta->working_dir,
			$_REQUEST['arguments_exec']
		);
		$logger->debug("SYNC DEBUG - DataTransfer object created");

		$dataLocations = $dataMeta->syncFiles();
		$logger->debug("SYNC DEBUG - syncFiles() completed", [
                'dataLocations' => $dataLocations,
                'count' => count($dataLocations),
            ]);
	} else {
		$logger->debug("Skipping DataTransfer — 'MareNostrum' not in site_list.");
	}
}

try {
	$jobMeta->prepareExecution($tool, $files, $dataLocations, $files_pub);
} catch (Exception $e) {
	$logger->error("Cannot prepare execution. " . $e->getMessage());
	redirect($GLOBALS['BASEURL'] . "workspace/");
}

if ($doSync) {
	try {
		$dataMeta->syncWorkingDir($user->getSecretsId());
	} catch (Exception $e) {
		$logger->error("Cannot sync working directory. " . $e->getMessage());
		redirect($GLOBALS['BASEURL'] . "workspace/");
	}
}

try {
	$pid = $jobMeta->submit($tool);
} catch (Exception $e) {
	$logger->error("Cannot submit job. " . $e->getMessage());
	redirect($GLOBALS['BASEURL'] . "workspace/");
}

addUserJob($_SESSION['userId'], $jobMeta->toDocument(), $jobMeta->pid);
$logger->info("Job submitted. PID = $pid");
$_SESSION['errorData']['Info'][] = "Job successfully sent! Monitor it at <b>" . $proj['name'] . " &rsaquo; " . $jobMeta->execution . " &rsaquo; " . $jobMeta->title . "</b>.";

redirect($GLOBALS['BASEURL'] . "workspace/");
