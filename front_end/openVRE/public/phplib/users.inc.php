<?php

use OpenVRE\LoggerFactory;
use OpenVRE\NotFoundException;
use OpenVRE\Permission;
use OpenVRE\User;
use OpenVRE\UserStatus;
use OpenVRE\UserType;


function getUsersLogger()
{
    static $logger = null;

    if ($logger === null) {
        $logger = LoggerFactory::getLogger('Users interface');
    }

    return $logger;
}


function checkLoggedIn()
{
    if (isset($_SESSION['userId'])) {
        $user = getUserById($_SESSION['userId']);
    }

    return isset($user) && ($user->getStatus() == UserStatus::Active->value);
}

function checkTermsOfUse(User $user): bool
{
    return $user->getTermsAccepted();
}

function checkAdmin()
{
    $user = getUserById($_SESSION['userId']);

    return isset($user) && ($user->getStatus() == UserStatus::Active->value) && (in_array($user->getType(), $GLOBALS['ADMIN']));
}

function checkToolDev()
{
    $user = getUserById($_SESSION['userId']);

    return isset($user) && ($user->getStatus() == UserStatus::Active->value) && (in_array($user->getType(), $GLOBALS['TOOLDEV']) || in_array($user->getType(), $GLOBALS['ADMIN']));
}


function base64UrlDecode($input)
{
    $remainder = strlen($input) % 4;
    if ($remainder) {
        $padlen = 4 - $remainder;
        $input .= str_repeat('=', $padlen);
    }
    return base64_decode(strtr($input, '-_', '+/'));
}


// create user - after being authentified by the Auth Server
function createUserFromToken($token, $userInfo = array())
{
    $userAttributes = array(
        "email"        => $userInfo['email'],
        "type"         => UserType::Registered->value
    );

    $_SESSION['userToken'] = $token;
    if (isset($userInfo) && $userInfo) {
        if (isset($userInfo['family_name'])) {
            $userAttributes['surname'] = $userInfo['family_name'];
        }

        if (isset($userInfo['given_name'])) {
            $userAttributes['name'] = $userInfo['given_name'];
        }

        if (isset($userInfo['provider'])) {
            $userAttributes['AuthProvider'] = $userInfo['provider'];
        }

        if (isset($userInfo['sub'])) {
            $userAttributes['secretsId'] = $userInfo['sub'];
        }

        if (isset($userInfo['roles'])) {
            $userAttributes['roles'] = explode(',', $userInfo['roles']);
        }

        $_SESSION['allowedDatasetIds'] = [];
        if (isset($userInfo['ga4gh_passport_v1'])) {
            $gh4ghPassport = $userInfo['ga4gh_passport_v1'];

            foreach ($gh4ghPassport as $gh4ghVisaJwt) {
                $gh4ghVisaTokenParts = explode(".", $gh4ghVisaJwt);
                $gh4ghTokenPayload = base64UrlDecode($gh4ghVisaTokenParts[1]);
                $gh4ghJwtPayload = json_decode($gh4ghTokenPayload);

                if ($gh4ghJwtPayload->ga4gh_visa_v1->type == "ControlledAccessGrants") {
                    array_push($_SESSION['allowedDatasetIds'], $gh4ghJwtPayload->ga4gh_visa_v1->value);
                }
            }
        }

        $_SESSION['tokenInfo'] = $userInfo;
    }

    $internalId = uniqid($GLOBALS['AppPrefix'] . "USER");
    $user = new User($userAttributes['email'], $userAttributes['secretsId'], $userAttributes['surname'], $userAttributes['name'], "", $userAttributes['type'], $GLOBALS['DISKLIMIT'], "", $userAttributes['AuthProvider'], $internalId, "", $userAttributes['roles'], []);

    $_SESSION['userId'] = $userAttributes['email']; // TODO: rename if email will not replace internalId attribute in User class (currently it is the same as _id but no as internalId)
    $_SESSION['internalUserId'] = $user->getInternalId();
    $_SESSION['userType'] = $user->getType();

    return $user;
}


function getUserById($id, $options = array()): ?User
{
    return $GLOBALS['usersCol']->findOne(["_id" => $id], $options);
}


function getUsersByFilter($filter, $options = array()): array
{
    return iterator_to_array($GLOBALS['usersCol']->find($filter, $options), false);
}


//delete user data from Mongo and disk
function delUser($id)
{
    $user = getUserById($id);
    if (is_null($user)) {
        getUsersLogger()->error("Cannot delete user $id. User not found.");
        throw new NotFoundException("Cannot delete user $id. User not found.");
    }

    $homePath = $user->getInternalId();
    $homeId = getGSFileId_fromPath($homePath, 1);
    if (is_null($homeId)) {
        getUsersLogger()->error("Cannot delete directory from database.");
        throw new NotFoundException("Cannot delete directory from database. Path $homePath not found.");
    }

    deleteGSDirBNS($homeId, 1);

    $rfn =  $GLOBALS['userDataDir'] . "/" . $homePath;
    if (is_dir($rfn)) {
        exec("rm -r \"$rfn\" 2>&1", $output);
    }

    $GLOBALS['usersCol']->deleteOne(array('_id' => $id));
}


function logoutUser()
{
    getUsersLogger()->info("User " . $_SESSION['internalUserId'] . " logging out");
    session_unset();
}

function logoutAnon()
{
    unset($_SESSION['userId']);
    unset($_SESSION['userToken']);
    unset($_SESSION['userInfo']);
}

function saveNewUser(User $user)
{
    return $GLOBALS['usersCol']->insertOne($user);
}

function updateUser($user)
{
    getUsersLogger()->info("Updating user " . $user->get_id());
    $GLOBALS['usersCol']->updateOne(array('_id' => $user->get_id()), array('$set' => $user), array('upsert=>true'));
}


// update attribute user document in Mongo
function modifyUser(string $login, array $attributeValueSet)
{
    $GLOBALS['usersCol']->updateOne(
        array('_id'   => $login),
        array('$set'  => $attributeValueSet),
        array('upsert' => true)
    );
}


function loadUser($userId, $impersonate)
{
    $user = getUserById($userId);
    if (is_null($user)) {
        getUsersLogger()->error("Requested user (_id = $userId) not found. Cannot load user.");
        throw new NotFoundException("Requested user (_id = $userId) not found. Cannot load user.");
    }

    if (empty($user->get_id()) || $user->getStatus() == UserStatus::Inactive->value) {
        getUsersLogger()->error("Requested user (_id = $userId) not found. Cannot load user.");
        throw new NotFoundException("Requested user (_id = $userId) not found. Cannot load user.");
    }

    $impersonating =  isset($_SESSION['userId']) && $_SESSION['userType'] == UserType::Admin->value && $impersonate;
    if ($impersonating) {
        getUsersLogger()->info("User $userId successfully impersonated");
    }

    return $user;
}


function loadUserWithToken(User $user, $userInfo, $token)
{
    if ($user->getStatus() == UserStatus::Inactive->value) {
        getUsersLogger()->error("Requested user is inactive. Cannot load user.");
        throw new UnexpectedValueException("Requested user is inactive. Cannot load user.");
    }

    $user->setLastLogin(moment());
    $user->setSecretsId($userInfo['sub']);
    $user->setRoles(explode(',', $userInfo['roles']));
    $_SESSION['userToken'] = $token;
    $_SESSION['tokenInfo'] = $userInfo;
    $_SESSION['userId'] = $user->get_id();
    $_SESSION['userType'] = $user->getType();
    $_SESSION['internalUserId'] = $user->getInternalId();

    // a session that ended inside a shared EHDS project must not carry it over
    if (function_exists('ehdsResetContextAtLogin')) {
        ehdsResetContextAtLogin();
        $reset = getUserById($user->get_id());
        if ($reset) {
            $user->setActiveProject($reset->getActiveProject());
            $user->setDataDir($reset->getDataDir());
        }
    }

    $_SESSION['allowedDatasetIds'] = [];
    if (isset($userInfo['ga4gh_passport_v1'])) {
        $gh4ghPassport = $userInfo['ga4gh_passport_v1'];

        foreach ($gh4ghPassport as $gh4ghVisaJwt) {
            $gh4ghVisaTokenParts = explode(".", $gh4ghVisaJwt);
            $gh4ghTokenPayload = base64UrlDecode($gh4ghVisaTokenParts[1]);
            $gh4ghJwtPayload = json_decode($gh4ghTokenPayload);

            if ($gh4ghJwtPayload->ga4gh_visa_v1->type == "ControlledAccessGrants") {
                array_push($_SESSION['allowedDatasetIds'], $gh4ghJwtPayload->ga4gh_visa_v1->value);
            }
        }
    }

    updateUser($user);

    $_SESSION['userVaultInfo'] = array(
        "vaultKey"     => null,
    );

    return $user;
}


function saveUserJobs($login, $jobInfo)
{
    getUsersLogger()->debug("Updating user $login with " . logJobsSummary($jobInfo));
    $GLOBALS['usersCol']->updateOne(
        array('_id' => $login),
        array('$set'   => array('lastJobs' => $jobInfo)),
        array('upsert' => true)
    );
}

function delUserJob($login, $pid)
{
    getUsersLogger()->debug("Deleting job $pid from user $login");
    $GLOBALS['usersCol']->updateOne(
        array('_id' => $login),
        array('$unset' => array("lastJobs.$pid" => 1))
    );
}


function addUserJob($login, $data, $pid)
{
    $pid = strval($pid);
    $lastJobs = getUserJobs($login);
    $lastJobs[$pid] = $data;
    getUsersLogger()->debug("Adding job to user $login: " . logJobSummary($data));
    $GLOBALS['usersCol']->updateOne(
        array('_id' => $login),
        array('$set'   => array('lastJobs' => $lastJobs)),
        array('upsert' => true)
    );
}


function getUserJobs($login): array
{
    /** @var ?OpenVRE\User $userWithJobs */
    $userWithJobs = $GLOBALS['usersCol']->findOne(
        array('_id' => $login, 'lastJobs' => array('$exists' => true)),
        array('projection' => array('lastJobs' => 1))
    );

    $lastJobs = $userWithJobs?->getLastJobs() ?? array();
    getUsersLogger()->debug("Jobs for user $login: " . logJobsSummary($lastJobs));

    return $lastJobs;
}

/**
 * @return User[] users with at least one job (only _id and lastJobs are hydrated)
 */
function getAllUserJobs(): array
{
    $cursor = $GLOBALS['usersCol']->find(
        array('lastJobs' => array('$exists' => true)),
        array('projection' => array('_id' => 1, 'lastJobs' => 1))
    );

    // lastJobs may be stored as an empty map or array; drop those users
    $usersWithJobs = array_values(array_filter(
        iterator_to_array($cursor, false),
        fn(User $user) => !empty($user->getLastJobs())
    ));

    getUsersLogger()->debug("Jobs for all users: " . logJson(array_map(
        fn(User $user) => array($user->get_id() => array_keys($user->getLastJobs())),
        $usersWithJobs
    )));

    return $usersWithJobs;
}


/**
 * @return array [pid => job] if the user has that job, empty array otherwise
 */
function getUserJobPid($login, $pid): array
{
    $pid = strval($pid);

    /** @var ?OpenVRE\User $userWithJob */
    $userWithJob = $GLOBALS['usersCol']->findOne(
        array('_id' => $login, "lastJobs.$pid" => array('$exists' => true)),
        array('projection' => array("lastJobs.$pid" => 1))
    );

    $job = $userWithJob?->getLastJobs()[$pid] ?? null;

    return $job === null ? array() : array($pid => $job);
}

function hasPermissions(string $userId, Permission $requiredPermission)
{
    $userPermissions = getUserPermissions($userId);

    return in_array($requiredPermission->value, $userPermissions);
}
