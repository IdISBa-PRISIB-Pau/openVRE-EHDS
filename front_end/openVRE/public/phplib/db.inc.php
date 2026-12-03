<?php

use OpenVRE\User;

$connectionUri = "mongodb://" . getenv('MONGO_CREDENTIALS') . "@" . getenv('MONGO_SERVER') . "/?authSource=" . getenv('MONGO_MAIN_DB');
$clientTypeMap = array('typeMap' => array('root' => 'array', 'document' => 'array', 'array' => 'array'));
$VREConn =  new MongoDB\Client($connectionUri, array('readConcernLevel' => 'local'), $clientTypeMap);


$dbname = getenv('MONGO_MAIN_DB');
$GLOBALS['mongodbClient']         = $VREConn;
$databaseConnection = $VREConn->getDatabase($dbname);
$userTypeMap = ['typeMap' => ['array' => 'array', 'root' => User::class, 'document' => 'array']];

$GLOBALS['usersCol']        = $databaseConnection->getCollection('users', $userTypeMap);
$GLOBALS['filesCol']        = $databaseConnection->files;
$GLOBALS['filesMetaCol']    = $databaseConnection->filesMetadata;
$GLOBALS['logMailCol']      = $databaseConnection->checkMail;
$GLOBALS['toolsCol']        = $databaseConnection->getCollection('tools');
$GLOBALS['fileFormatsCol']  = $databaseConnection->file_formats;
$GLOBALS['dataTypesCol']    = $databaseConnection->data_types;
$GLOBALS['helpsCol']        = $databaseConnection->helps;
$GLOBALS['sampleDataCol']   = $databaseConnection->sampleData;
$GLOBALS['actionLogs']      = $databaseConnection->action_logs;
$GLOBALS['rolePermissions']      = $databaseConnection->role_permissions;
$GLOBALS['sitesCol']   = $databaseConnection->sites;
$GLOBALS['ehdsDatasetsCol']  = $databaseConnection->ehds_datasets;
$GLOBALS['ehdsPermitsCol']   = $databaseConnection->ehds_permits;
$GLOBALS['ehdsOutputsCol']   = $databaseConnection->ehds_output_requests;
$GLOBALS['ehdsAuditCol']     = $databaseConnection->ehds_audit;
$GLOBALS['ehdsContextsCol']  = $databaseConnection->ehds_contexts;
