<?php

// User may be missing (e.g. session ended or user not stored), render the bar anyway
$user = isset($_SESSION['userId']) ? getUserById($_SESSION['userId']) : null;
$firstLetterName =  substr($user?->getName() ?? '', 0, 1);
$firstLetterSurname =  substr($user?->getSurname() ?? '', 0, 1);

$avatarColors = array('#0f7e8c', '#a3d86d', '#9113ff', '#edc642', '#2ac5a3', '#ffb858', '#955216');
$bgColorAvatar = array_rand($avatarColors, 1);

$filename = glob('../assets/avatars/' . $_SESSION['internalUserId'] . '.*');
$avatarImg = (isset($filename[0]) ? $filename[0] : false);
if (file_exists($avatarImg)) {
    $avatarExists = 1;
    $dispClassAv1 = '';
    $dispClassAv2 = ' display-hide';
} else {
    $avatarExists = 0;
    $dispClassAv2 = '';
    $dispClassAv1 = ' display-hide';
}

?>

<!-- BEGIN HEADER -->
<div class="page-header navbar navbar-fixed-top">
    <!-- BEGIN HEADER INNER -->
    <div class="page-header-inner ">
        <!-- BEGIN LOGO -->
        <div class="page-logo">
            <a href="workspace/">
                <img src="assets/layouts/layout/img/org_logo.svg" alt="logo" class="logo-default" style="width:132px;height:50px" />
            </a>
            <div class="menu-toggler sidebar-toggler">
                <span></span>
            </div>
        </div>
        <!-- END LOGO -->
        <!-- BEGIN RESPONSIVE MENU TOGGLER -->
        <a href="javascript:;" class="menu-toggler responsive-toggler" data-toggle="collapse" data-target=".navbar-collapse">
            <span></span>
        </a>
        <!-- END RESPONSIVE MENU TOGGLER -->
        <!-- BEGIN TOP NAVIGATION MENU -->
        <div class="top-menu">
            <div class="display-hide" id="session-expire-top"> <i class="glyphicon glyphicon-time"></i> Your session will expire in <span>60</span> seconds </div>

            <?php if (function_exists('ehdsContext') && ($ehdsBannerCtx = ehdsContext())): ?>
                <form action="applib/ehdsAction.php" method="post" style="float:left;margin:17px 20px;font-size:13px;">
                    <input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
                    <input type="hidden" name="op" value="project_leave">
                    <span style="background:#e3eef6;border:1px solid #1f5f8b;color:#1f5f8b;border-radius:4px;padding:5px 10px;">
                        <i class="fa fa-lock"></i> Shared project <strong><?php echo ehdsH($ehdsBannerCtx['projectName']); ?></strong>
                        &middot; <?php echo $ehdsBannerCtx['role'] === 'pi' ? 'principal investigator' : 'investigator'; ?>
                        &middot; <button type="submit" class="btn btn-link" style="padding:0;vertical-align:baseline;font-size:13px;">Leave project</button>
                    </span>
                </form>
            <?php endif; ?>

            <?php if (in_array($_SESSION['userType'], $GLOBALS['NO_GUEST'])) { ?>
                <ul class="nav navbar-nav pull-right">

                    <!-- BEGIN USER LOGIN DROPDOWN -->
                    <!-- DOC: Apply "dropdown-dark" class after below "dropdown-extended" to change the dropdown styte -->
                    <li class="dropdown dropdown-user">
                        <a href="javascript:;" class="dropdown-toggle" data-toggle="dropdown" data-hover="dropdown" data-close-others="true">
                            <img alt="" class="img-circle<?php echo $dispClassAv1; ?>" id="avatar-with-picture" src="<?php echo $avatarImg; ?>" />
                            <div class="img-circle<?php echo $dispClassAv2; ?>" id="avatar-no-picture" style="background-color:<?php echo $avatarColors[$bgColorAvatar]; ?>"><?php echo $firstLetterName . $firstLetterSurname; ?></div>
                            <span class="username username-hide-on-mobile"><?php echo htmlspecialchars($user?->getName() ?? ''); ?></span>
                            <i class="fa fa-angle-down"></i>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-default">

                            <li>
                                <a href="user/usrProfile.php">
                                    <i class="glyphicon glyphicon-user"></i> My Profile </a>
                            </li>
                            <?php if ((in_array($_SESSION['userType'], $GLOBALS['ADMIN'])) && (!in_array($_SESSION['userType'], $GLOBALS['TOOLDEV']))) { ?>
                                <li>
                                    <a href="admin/dashboard.php">
                                        <i class="glyphicon glyphicon-dashboard"></i> Dashboard </a>
                                </li>
                            <?php } ?>
                            <li class="divider"> </li>
                            <li>
                                <a id="logout-button" href="<?php echo $GLOBALS['URL'] . 'redirect_uri?logout=' . $GLOBALS['URL_logout']; ?>">
                                    <i class="fa fa-power-off" style="font-size:16px;"></i> Log Out </a>
                            </li>
                        </ul>
                    </li>
                    <!-- END USER LOGIN DROPDOWN -->
                </ul>
            <?php } else { ?>

                <ul class="nav navbar-nav pull-right">
                    <li class="dropdown dropdown-user">
                        <a href="<?php echo $GLOBALS['URL_login']; ?>" class="dropdown-toggle" style="padding-right:15px;">
                            <i class="fa fa-sign-in" style="font-size: 23px;position: relative;top: 3px;color: grey;"></i>
                            <span class="username username-hide-on-mobile" style="color: grey;">Log In</span>
                        </a>
                    </li>
                </ul>
            <?php } ?>
        </div>
        <!-- END TOP NAVIGATION MENU -->
    </div>
    <!-- END HEADER INNER -->
</div>
<!-- END HEADER -->