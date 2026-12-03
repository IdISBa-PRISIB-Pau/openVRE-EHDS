<?php

use OpenVRE\Permission;

require __DIR__ . "/../../config/bootstrap.php";
redirectOutside();

if (!ehdsCan(Permission::UploadDataset)) {
	redirect($GLOBALS['BASEURL'] . "workspace/");
}

$ehdsTitle = "Data holder";
$ehdsRole = "holder";
$dataTypes = ehdsListDataTypes();
$fileFormats = ehdsListFileFormats();
$ehdsDatasets = ehdsListDatasets(['holderUserId' => $_SESSION['userId']]);
$open = array_filter($ehdsDatasets, fn($d) => in_array($d['state'], ['staged', 'returned'], true));
$stateLabels = ['staged' => 'Awaiting HDAB review', 'returned' => 'Returned by the HDAB', 'available' => 'Available', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];

require __DIR__ . "/layout_top.inc.php";

?>
<div class="row">
	<div class="col-md-12">
		<div class="portlet light bordered">
			<div class="portlet-title">
				<div class="caption"><span class="caption-subject font-dark bold uppercase">Make data available to the HDAB</span></div>
			</div>
			<div class="portlet-body">
				<p>Files are held in an HDAB-controlled staging area. They become visible to researchers only after the HDAB approves the dataset and a data permit covers it.</p>
				<form action="applib/ehdsAction.php" method="post" enctype="multipart/form-data">
					<input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
					<input type="hidden" name="op" value="dataset_upload">
					<div class="form-group">
						<label>Add to an open dataset, or create a new one</label>
						<select class="form-control" name="dataset_id" id="ehds-dataset-select">
							<option value="">New dataset</option>
							<?php foreach ($open as $d): ?>
								<option value="<?php echo ehdsH($d['_id']); ?>"><?php echo ehdsH($d['title']); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div id="ehds-new-dataset">
						<div class="row">
							<div class="col-md-6">
								<div class="form-group"><label>Title *</label><input type="text" class="form-control" name="title"></div>
							</div>
							<div class="col-md-6">
								<div class="form-group"><label>Holder organisation</label><input type="text" class="form-control" name="holder_org"></div>
							</div>
						</div>
						<div class="form-group"><label>Description (dataset description, Art. 60(3))</label><textarea class="form-control" name="description" rows="3"></textarea></div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group"><label>Data type *</label>
									<select class="form-control" name="data_type" required>
										<option value="">Select the data type</option>
										<?php foreach ($dataTypes as $dt): ?><option value="<?php echo ehdsH($dt); ?>"><?php echo ehdsH($dt); ?></option><?php endforeach; ?>
									</select>
									<span class="help-block">Tools only offer files whose data type matches their input.</span></div>
							</div>
							<div class="col-md-6">
								<div class="form-group"><label>File format</label>
									<select class="form-control" name="format">
										<option value="">Not specified</option>
										<?php foreach ($fileFormats as $ff): ?><option value="<?php echo ehdsH($ff); ?>"><?php echo ehdsH($ff); ?></option><?php endforeach; ?>
									</select></div>
							</div>
						</div>
					</div>
					<div class="form-group"><label>Files *</label><input type="file" name="files[]" multiple required></div>
					<button type="submit" class="btn green"><i class="fa fa-upload"></i> Upload to staging</button>
				</form>
			</div>
		</div>

		<?php require __DIR__ . "/holder_variables.inc.php"; ?>

		<div class="portlet light bordered">
			<div class="portlet-title">
				<div class="caption"><span class="caption-subject font-dark bold uppercase">My datasets</span></div>
			</div>
			<div class="portlet-body">
				<table class="table table-striped table-bordered">
					<thead>
						<tr><th>Title</th><th>Files</th><th>State</th><th>HDAB note</th><th></th></tr>
					</thead>
					<tbody>
						<?php foreach ($ehdsDatasets as $d): ?>
							<tr>
								<td><?php echo ehdsH($d['title']); ?></td>
								<td><?php echo count($d['files']); ?></td>
								<td><?php echo ehdsH($stateLabels[$d['state']] ?? $d['state']); ?></td>
								<td><?php echo ehdsH($d['decisionNote'] ?? ''); ?></td>
								<td>
									<?php if (in_array($d['state'], ['staged', 'returned', 'available'], true)): ?>
										<form action="applib/ehdsAction.php" method="post" style="display:inline">
											<input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
											<input type="hidden" name="op" value="dataset_withdraw">
											<input type="hidden" name="dataset_id" value="<?php echo ehdsH($d['_id']); ?>">
											<button class="btn btn-xs red btn-outline" type="submit">Withdraw</button>
										</form>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						<?php if (!$ehdsDatasets): ?><tr><td colspan="5">No datasets yet.</td></tr><?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>
	</div>
</div>
<script>
	document.addEventListener('DOMContentLoaded', function() {
		var select = document.getElementById('ehds-dataset-select');
		var block = document.getElementById('ehds-new-dataset');
		function toggle() { block.style.display = select.value === '' ? '' : 'none'; }
		select.addEventListener('change', toggle);
		toggle();
	});
</script>
<?php require __DIR__ . "/layout_bottom.inc.php";
