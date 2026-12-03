<?php

// Holder page: classify variables, handle datasets returned by the HDAB. Expects $ehdsDatasets and $stateLabels.
$ehdsOpenDatasets = array_filter($ehdsDatasets, fn($d) => in_array($d['state'], ['staged', 'returned'], true));
$ehdsCsrf = ehdsH(ehdsCsrfToken());

foreach ($ehdsOpenDatasets as $d):
	$tables = ehdsDatasetTables($d);
	$varMap = ehdsVariableMap($d);
	$missing = ehdsUnclassified($d);
	$returned = $d['state'] === 'returned';
	?>
	<div class="portlet light bordered">
		<div class="portlet-title">
			<div class="caption">
				<span class="caption-subject font-dark bold uppercase"><?php echo ehdsH($d['title']); ?></span>
				<span class="caption-helper"><?php echo ehdsH($stateLabels[$d['state']] ?? $d['state']); ?></span>
			</div>
		</div>
		<div class="portlet-body">
			<?php if ($returned): ?>
				<div class="alert alert-warning" style="background:#fcf8e3;border-color:#ebdca0;color:#6b5210">
					<strong>The HDAB returned this dataset.</strong> <?php echo ehdsH($d['decisionNote'] ?? ''); ?>
					<?php if (!empty($d['requiredTreatments'])): ?>
						<ul style="margin:8px 0 0 0">
							<?php foreach ($d['requiredTreatments'] as $file => $columns): ?>
								<li><strong><?php echo ehdsH($file); ?>:</strong> <?php echo ehdsH(ehdsDescribeTreatments($columns)); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<p style="margin:8px 0 0 0">Apply the changes to your files, remove the old file below, upload the corrected one with &ldquo;Add to an existing dataset&rdquo; above, classify its variables, then resubmit.</p>
				</div>
			<?php endif; ?>

			<h4>Files</h4>
			<table class="table table-condensed">
				<?php foreach ($d['files'] as $f): ?>
					<tr>
						<td><?php echo ehdsH($f['name']); ?> <small>(<?php echo ehdsH(formatSize((int) $f['size'])); ?>)</small></td>
						<td style="width:1%;white-space:nowrap">
							<form action="applib/ehdsAction.php" method="post" style="display:inline">
								<input type="hidden" name="csrf" value="<?php echo $ehdsCsrf; ?>">
								<input type="hidden" name="op" value="dataset_remove_file">
								<input type="hidden" name="dataset_id" value="<?php echo ehdsH($d['_id']); ?>">
								<input type="hidden" name="file" value="<?php echo ehdsH($f['name']); ?>">
								<button class="btn btn-xs red btn-outline" type="submit">Remove</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>

			<?php if ($tables): ?>
				<h4>Classify the variables
					<?php if ($missing): ?><span class="label label-warning"><?php echo count($missing); ?> not classified</span>
					<?php else: ?><span class="label label-success">classified</span><?php endif; ?>
				</h4>
				<p>The HDAB uses this to decide how the data must be anonymised or pseudonymised before researchers get access. Classify every column of every table.</p>
				<form action="applib/ehdsAction.php" method="post">
					<input type="hidden" name="csrf" value="<?php echo $ehdsCsrf; ?>">
					<input type="hidden" name="op" value="dataset_classify">
					<input type="hidden" name="dataset_id" value="<?php echo ehdsH($d['_id']); ?>">
					<?php foreach ($tables as $file => $columns): ?>
						<h5><strong><?php echo ehdsH($file); ?></strong></h5>
						<table class="table table-striped table-bordered table-condensed">
							<thead><tr><th>Column</th><th>Class</th><th>Note (optional, e.g. &ldquo;already pseudonymised&rdquo;)</th></tr></thead>
							<tbody>
								<?php foreach ($columns as $column): ?>
									<?php $cur = $varMap[$file][$column] ?? ['class' => '', 'note' => '']; ?>
									<tr>
										<td><code><?php echo ehdsH($column); ?></code></td>
										<td>
											<select class="form-control input-sm" name="class[<?php echo ehdsH($file); ?>][<?php echo ehdsH($column); ?>]" required>
												<option value="">Select a class</option>
												<?php foreach (EHDS_VAR_CLASSES as $key => $label): ?>
													<option value="<?php echo ehdsH($key); ?>"<?php echo $cur['class'] === $key ? ' selected' : ''; ?>><?php echo ehdsH($label); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td><input type="text" class="form-control input-sm" name="note[<?php echo ehdsH($file); ?>][<?php echo ehdsH($column); ?>]" value="<?php echo ehdsH($cur['note']); ?>"></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endforeach; ?>
					<button class="btn green" type="submit"><i class="fa fa-save"></i> Save classification</button>
				</form>
			<?php else: ?>
				<p><em>No tabular (CSV/TSV) files in this dataset, so there are no variables to classify.</em></p>
			<?php endif; ?>

			<?php if ($returned): ?>
				<form action="applib/ehdsAction.php" method="post" style="margin-top:15px">
					<input type="hidden" name="csrf" value="<?php echo $ehdsCsrf; ?>">
					<input type="hidden" name="op" value="dataset_resubmit">
					<input type="hidden" name="dataset_id" value="<?php echo ehdsH($d['_id']); ?>">
					<button class="btn blue" type="submit"><i class="fa fa-paper-plane"></i> Resubmit to the HDAB</button>
				</form>
			<?php endif; ?>
		</div>
	</div>
<?php endforeach; ?>
