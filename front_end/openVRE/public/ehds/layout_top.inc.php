<?php

// Shared page start for the EHDS pages. Expects $ehdsTitle. Included at the top level of each page.
require __DIR__ . "/../htmlib/header.inc.php";

?>
<body class="page-header-fixed page-sidebar-closed-hide-logo page-content-white page-container-bg-solid page-sidebar-fixed">
	<div class="page-wrapper">

		<?php
		require __DIR__ . "/../htmlib/top.inc.php";
		require __DIR__ . "/../htmlib/menu.inc.php";
		?>

		<div class="page-content-wrapper">
			<div class="page-content">
				<div class="page-bar">
					<ul class="page-breadcrumb">
						<li>
							<a href="home/">Home</a>
							<i class="fa fa-circle"></i>
						</li>
						<li>
							<span>EHDS</span>
							<i class="fa fa-circle"></i>
						</li>
						<li>
							<span><?php echo ehdsH($ehdsTitle); ?></span>
						</li>
					</ul>
				</div>
				<h1 class="page-title"> <?php echo ehdsH($ehdsTitle); ?></h1>

				<?php
				foreach ($_SESSION['ehds_flash'] ?? [] as $flash) {
					$ehdsAlertColors = [
						'success' => 'background:#dff0d8;border-color:#c3e0b5;color:#2b542c !important;font-weight:600',
						'danger'  => 'background:#f2dede;border-color:#e4b9b9;color:#7a1f1f !important;font-weight:600',
						'warning' => 'background:#fcf8e3;border-color:#ebdca0;color:#6b5210 !important;font-weight:600',
						'info'    => 'background:#d9edf7;border-color:#b5dcee;color:#1b4a63 !important;font-weight:600',
					];
					$ehdsStyle = $ehdsAlertColors[$flash['type']] ?? $ehdsAlertColors['info'];
					echo '<div class="alert alert-' . ehdsH($flash['type']) . '" style="' . $ehdsStyle . '">' . ehdsH($flash['msg']) . '</div>';
				}
				unset($_SESSION['ehds_flash']);

				require_once __DIR__ . "/workflow.inc.php";
				ehdsWorkflowDiagram($ehdsRole ?? '');
				?>
