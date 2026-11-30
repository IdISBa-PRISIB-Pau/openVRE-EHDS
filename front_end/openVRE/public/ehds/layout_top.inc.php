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
					echo '<div class="alert alert-' . ehdsH($flash['type']) . '">' . ehdsH($flash['msg']) . '</div>';
				}
				unset($_SESSION['ehds_flash']);
				?>
