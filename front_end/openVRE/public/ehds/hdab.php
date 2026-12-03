<?php

use OpenVRE\Permission;

require __DIR__ . "/../../config/bootstrap.php";
redirectOutside();

$canDatasets = ehdsCan(Permission::DecideDataset);
$canPermits = ehdsCan(Permission::DecidePermit);
$canReview = ehdsCan(Permission::ReviewOutput);
if (!$canDatasets && !$canPermits && !$canReview) {
	redirect($GLOBALS['BASEURL'] . "workspace/");
}

ehdsExpirePermits();

$ehdsTitle = "Health data access body";
$ehdsRole = "hdab";
$staged = $canDatasets ? ehdsListDatasets(['state' => 'staged']) : [];
$requested = $canPermits ? ehdsListPermits(['status' => 'requested']) : [];
$active = $canPermits ? array_filter(ehdsListPermits(['status' => 'approved']), 'ehdsPermitIsActive') : [];
$pending = $canReview ? ehdsListReleases(['status' => 'pending']) : [];
$imports = $canReview ? ehdsListImports() : [];
$audit = iterator_to_array($GLOBALS['ehdsAuditCol']->find([], ['sort' => ['ts' => -1], 'limit' => 50]), false);
$datasetTitles = [];
foreach (ehdsListDatasets() as $d) {
	$datasetTitles[$d['_id']] = $d['title'];
}
$toolList = $canPermits ? ehdsListTools() : [];
$csrf = ehdsH(ehdsCsrfToken());

// one section per page view (menu entries), default: the first one with something waiting
$ehdsViews = [];
foreach (ehdsHdabMenu() as $item) {
	$ehdsViews[$item['view']] = $item;
}
$ehdsView = (string) ($_GET['v'] ?? '');
if (!isset($ehdsViews[$ehdsView])) {
	$ehdsView = array_key_first($ehdsViews) ?? 'audit';
	foreach ($ehdsViews as $view => $item) {
		if ($item['badge'] > 0) {
			$ehdsView = $view;
			break;
		}
	}
}
$ehdsTitle = $ehdsViews[$ehdsView]['label'] ?? $ehdsTitle;

require __DIR__ . "/layout_top.inc.php";

?>
<div class="row">
	<div class="col-md-12">

		<?php if ($canDatasets && $ehdsView === 'datasets'): ?>
			<div class="portlet light bordered">
				<div class="portlet-title">
					<div class="caption"><span class="caption-subject font-dark bold uppercase">Datasets from data holders</span></div>
				</div>
				<div class="portlet-body">
					<?php foreach ($staged as $d): ?>
						<div class="well">
							<h4><?php echo ehdsH($d['title']); ?> <small><?php echo ehdsH($d['holderOrg']); ?> · <?php echo ehdsH($d['holderUserId']); ?></small></h4>
							<p><?php echo ehdsH($d['description']); ?></p>
							<?php
							$tables = ehdsDatasetTables($d);
							$varMap = ehdsVariableMap($d);
							$missing = ehdsUnclassified($d);
							?>
							<table class="table table-condensed">
								<tr><th>File</th><th>Size</th><th>SHA-256</th></tr>
								<?php foreach ($d['files'] as $f): ?>
									<tr><td><?php echo ehdsH($f['name']); ?></td><td><?php echo ehdsH(formatSize((int) $f['size'])); ?></td><td><code><?php echo ehdsH($f['sha256']); ?></code></td></tr>
								<?php endforeach; ?>
							</table>
							<form action="applib/ehdsAction.php" method="post">
								<input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
								<input type="hidden" name="op" value="dataset_decide">
								<input type="hidden" name="dataset_id" value="<?php echo ehdsH($d['_id']); ?>">

								<?php if ($tables): ?>
									<h4>Variables and treatment</h4>
									<?php if ($missing): ?>
										<div class="alert alert-warning" style="background:#fcf8e3;border-color:#ebdca0;color:#6b5210">The holder has not classified <?php echo count($missing); ?> variable(s) yet (for example <?php echo ehdsH($missing[0]); ?>). Return the dataset to the holder, or wait for the classification, before approving or treating it.</div>
									<?php endif; ?>
									<p>Choose, per column, how the data is prepared before researchers get access (Art. 66: anonymised where the purpose allows it, pseudonymised otherwise). Direct identifiers must be removed or pseudonymised. <strong>Preview</strong> shows the effect on k-anonymity without changing anything.</p>
									<?php foreach ($tables as $file => $columns): ?>
										<h5><strong><?php echo ehdsH($file); ?></strong></h5>
										<table class="table table-striped table-bordered table-condensed">
											<thead><tr><th>Column</th><th>Class (holder)</th><th>Holder note</th><th>Treatment</th><th>Parameter</th></tr></thead>
											<tbody>
												<?php foreach ($columns as $column): ?>
													<?php
													$var = $varMap[$file][$column] ?? ['class' => '', 'note' => ''];
													$draft = $_SESSION['ehds_draft'][$d['_id']] ?? [];
													$suggest = $draft['treat'][$file][$column] ?? ($var['class'] === 'direct_identifier' ? 'drop' : 'none');
													$paramValue = $draft['param'][$file][$column] ?? '';
													?>
													<tr>
														<td><code><?php echo ehdsH($column); ?></code></td>
														<td><?php echo $var['class'] ? ehdsH(EHDS_VAR_CLASSES[$var['class']] ?? $var['class']) : '<em>not classified</em>'; ?></td>
														<td><?php echo ehdsH($var['note']); ?></td>
														<td>
															<select class="form-control input-sm" name="treat[<?php echo ehdsH($file); ?>][<?php echo ehdsH($column); ?>]">
																<?php foreach (EHDS_TREATMENT_METHODS as $method => $def): ?>
																	<option value="<?php echo ehdsH($method); ?>"<?php echo $method === $suggest ? ' selected' : ''; ?>><?php echo ehdsH($def[0]); ?></option>
																<?php endforeach; ?>
															</select>
														</td>
														<td><input type="text" class="form-control input-sm" name="param[<?php echo ehdsH($file); ?>][<?php echo ehdsH($column); ?>]" value="<?php echo ehdsH(is_scalar($paramValue) ? (string) $paramValue : ''); ?>" placeholder="band width / year or month / characters / minimum count"></td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									<?php endforeach; ?>
								<?php endif; ?>

								<div class="form-group"><label>How was the data prepared (pseudonymised / anonymised, Art. 57(1)(b))? Required to approve as is; filled in automatically when you treat the dataset here</label><textarea class="form-control" name="preparation" rows="2"><?php echo ehdsH($_SESSION['ehds_draft'][$d['_id']]['preparation'] ?? ''); ?></textarea></div>
								<div class="form-group"><label>Note to the holder / justification (required to return or reject)</label><input type="text" class="form-control" name="note" value="<?php echo ehdsH($_SESSION['ehds_draft'][$d['_id']]['note'] ?? ''); ?>"></div>
								<?php if ($tables): ?>
									<button class="btn default" type="submit" name="decision" value="preview"><i class="fa fa-eye"></i> Preview treatment</button>
									<button class="btn green" type="submit" name="decision" value="treat"><i class="fa fa-magic"></i> Apply treatment and publish</button>
									<button class="btn blue btn-outline" type="submit" name="decision" value="return"><i class="fa fa-undo"></i> Return to holder with these treatments</button>
								<?php endif; ?>
								<button class="btn green btn-outline" type="submit" name="decision" value="approve">Approve as is</button>
								<button class="btn red btn-outline" type="submit" name="decision" value="reject">Reject</button>
							</form>
						</div>
					<?php endforeach; ?>
					<?php if (!$staged): ?><p>No datasets awaiting review.</p><?php endif; ?>
				</div>
			</div>
		<?php endif; ?>

		<?php if ($canPermits && $ehdsView === 'permits'): ?>
			<div class="portlet light bordered">
				<div class="portlet-title">
					<div class="caption"><span class="caption-subject font-dark bold uppercase">Permit applications</span></div>
				</div>
				<div class="portlet-body">
					<?php foreach ($requested as $p): ?>
						<div class="well">
							<h4><?php echo ehdsH($p['projectName']); ?> <small>PI: <?php echo ehdsH($p['principalInvestigator']); ?></small></h4>
							<p><strong>Datasets:</strong> <?php echo ehdsH(implode(', ', array_map(fn($id) => $datasetTitles[$id] ?? $id, (array) $p['datasetIds']))); ?></p>
							<p><strong>Authorised persons:</strong> <?php echo ehdsH(implode(', ', (array) $p['authorisedUsers'])); ?></p>
							<p><strong>Purpose:</strong> <?php echo ehdsH($p['purpose']); ?></p>
							<p><strong>Supporting documents:</strong>
								<?php foreach ((array) ($p['documents'] ?? []) as $doc): ?>
									<a class="btn btn-xs blue" href="applib/ehdsAction.php?op=permit_doc&permit=<?php echo urlencode($p['_id']); ?>&kind=<?php echo urlencode($doc['kind']); ?>"><i class="fa fa-download"></i> <?php echo ehdsH($doc['label']); ?></a>
									<small><?php echo ehdsH($doc['name']); ?> (sha256 <?php echo ehdsH(substr($doc['sha256'], 0, 12)); ?>…)</small>&nbsp;
								<?php endforeach; ?>
								<?php if (empty($p['documents'])): ?><em>none attached</em><?php endif; ?>
							</p>
							<?php if (!empty($p['ethicsNotRequired'])): ?><p><strong>Ethics assessment:</strong> the applicant states it is not required. Reason: <?php echo ehdsH($p['ethicsNotRequired']); ?></p><?php endif; ?>
							<?php if (!empty($p['requestedUntil'])): ?><p><strong>Requested end date:</strong> <?php echo ehdsH($p['requestedUntil']); ?></p><?php endif; ?>
							<form action="applib/ehdsAction.php" method="post">
								<input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
								<input type="hidden" name="op" value="permit_decide">
								<input type="hidden" name="permit_id" value="<?php echo ehdsH($p['_id']); ?>">
								<div class="row">
									<div class="col-md-3"><div class="form-group"><label>Valid until (max <?php echo EHDS_MAX_PERMIT_YEARS; ?> years)</label><input type="date" class="form-control" name="valid_to" value="<?php echo ehdsH($p['requestedUntil'] ?? ''); ?>"></div></div>
									<div class="col-md-5"><div class="form-group"><label>Allowed tools</label>
										<?php foreach ($toolList as $t): ?>
											<label style="display:flex;align-items:flex-start;gap:8px;font-weight:normal;margin:2px 0;cursor:pointer"><input type="checkbox" name="allowed_tools[]" value="<?php echo ehdsH($t['id']); ?>" style="position:static;margin:3px 0 0 0;flex:none"> <span><?php echo ehdsH($t['name']); ?> <small>(<?php echo ehdsH($t['id']); ?><?php echo $t['interactive'] ? ', interactive' : ''; ?>)</small></span></label>
										<?php endforeach; ?>
										<?php if (!$toolList): ?><p class="help-block">No active tools are registered.</p><?php endif; ?>
										<span class="help-block">Tick the tools this project may run. If none is ticked, all non-interactive tools are allowed; interactive tools must always be ticked.</span>
									</div></div>
									<div class="col-md-4"><div class="form-group"><label>Specific conditions</label><input type="text" class="form-control" name="conditions"></div></div>
								</div>
								<div class="form-group"><label>Justification (required to refuse)</label><input type="text" class="form-control" name="justification"></div>
								<button class="btn green" type="submit" name="decision" value="approve">Issue permit</button>
								<button class="btn red btn-outline" type="submit" name="decision" value="reject">Refuse</button>
							</form>
						</div>
					<?php endforeach; ?>
					<?php if (!$requested): ?><p>No applications awaiting a decision.</p><?php endif; ?>

				</div>
			</div>
		<?php endif; ?>

		<?php if ($canPermits && $ehdsView === 'active'): ?>
			<div class="portlet light bordered">
				<div class="portlet-title">
					<div class="caption"><span class="caption-subject font-dark bold uppercase">Active permits</span></div>
				</div>
				<div class="portlet-body">
					<table class="table table-striped table-bordered">
						<thead><tr><th>Project</th><th>PI</th><th>Datasets</th><th>Valid until</th><th>Tools</th><th></th></tr></thead>
						<tbody>
							<?php foreach ($active as $p): ?>
								<tr>
									<td><?php echo ehdsH($p['projectName']); ?></td>
									<td><?php echo ehdsH($p['principalInvestigator']); ?></td>
									<td><?php echo ehdsH(implode(', ', array_map(fn($id) => $datasetTitles[$id] ?? $id, (array) $p['datasetIds']))); ?></td>
									<td><?php echo ehdsH(ehdsDate($p['validTo'])); ?></td>
									<td><?php echo ehdsH(implode(', ', (array) $p['allowedTools'])); ?></td>
									<td>
										<form action="applib/ehdsAction.php" method="post" class="form-inline">
											<input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
											<input type="hidden" name="op" value="permit_revoke">
											<input type="hidden" name="permit_id" value="<?php echo ehdsH($p['_id']); ?>">
											<input type="text" class="form-control input-sm" name="reason" placeholder="Reason" required>
											<button class="btn btn-xs red" type="submit">Revoke</button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
							<?php if (!$active): ?><tr><td colspan="6">No active permits.</td></tr><?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		<?php endif; ?>

		<?php if ($canReview && $ehdsView === 'releases'): ?>
			<div class="portlet light bordered">
				<div class="portlet-title">
					<div class="caption"><span class="caption-subject font-dark bold uppercase">Result release requests</span></div>
				</div>
				<div class="portlet-body">
					<?php foreach ($pending as $r): ?>
						<div class="well">
							<h4>Request <?php echo ehdsH($r['_id']); ?> <small>by <?php echo ehdsH($r['requestedBy']); ?> · <?php echo ehdsH(ehdsDate($r['createdAt'])); ?></small></h4>
							<p><strong>Researcher's statement:</strong> <?php echo ehdsH($r['justification']); ?></p>
							<table class="table table-condensed">
								<tr><th>File</th><th>Size</th><th>SHA-256</th><th></th></tr>
								<?php foreach ($r['files'] as $f): ?>
									<tr>
										<td><?php echo ehdsH($f['name']); ?></td>
										<td><?php echo ehdsH(formatSize((int) $f['size'])); ?></td>
										<td><code><?php echo ehdsH($f['sha256']); ?></code></td>
										<td><a class="btn btn-xs blue" href="applib/ehdsAction.php?op=review_file&request=<?php echo urlencode($r['_id']); ?>&file=<?php echo urlencode($f['fileId']); ?>"><i class="fa fa-download"></i> Inspect</a></td>
									</tr>
								<?php endforeach; ?>
							</table>
							<form action="applib/ehdsAction.php" method="post">
								<input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
								<input type="hidden" name="op" value="release_decide">
								<input type="hidden" name="request_id" value="<?php echo ehdsH($r['_id']); ?>">
								<div class="checkbox"><label><input type="checkbox" name="confirm_non_personal" value="1"> I have checked that these files contain only non-personal data, including anonymised statistical data (Art. 73(2))</label></div>
								<div class="form-group"><label>Comment (required to reject)</label><input type="text" class="form-control" name="comment"></div>
								<button class="btn green" type="submit" name="decision" value="approve">Authorise download</button>
								<button class="btn red btn-outline" type="submit" name="decision" value="reject">Reject</button>
							</form>
						</div>
					<?php endforeach; ?>
					<?php if (!$pending): ?><p>No release requests awaiting review.</p><?php endif; ?>
				</div>
			</div>
		<?php endif; ?>

		<?php if ($canReview && $ehdsView === 'imports'): ?>
			<div class="portlet light bordered">
				<div class="portlet-title">
					<div class="caption"><span class="caption-subject font-dark bold uppercase">Files imported by researchers</span></div>
				</div>
				<div class="portlet-body">
					<p>Files researchers uploaded into permit-bound projects (for example dictionaries or code mappings). While a file is unchanged since the import, the researcher can use and download it freely. As soon as it is modified, it is treated like any result and needs your release. Download a file to check that it contains no personal data; the content is compared by its SHA-256.</p>
					<table class="table table-striped table-bordered">
						<thead><tr><th>Project</th><th>Researcher</th><th>File</th><th>Size</th><th>Imported</th><th>SHA-256</th><th>Now</th><th></th></tr></thead>
						<tbody>
							<?php foreach ($imports as $f): ?>
								<tr>
									<td><?php echo ehdsH($f['project'] ?? ''); ?></td>
									<td><?php echo ehdsH($f['ehds_import']['by'] ?? ''); ?></td>
									<td><?php echo ehdsH(basename($f['path'])); ?></td>
									<td><?php echo ehdsH(formatSize((int) $f['ehds_import']['size'])); ?></td>
									<td><?php echo ehdsH(ehdsDate($f['ehds_import']['at'] ?? '')); ?></td>
									<td><small><code><?php echo ehdsH(substr((string) $f['ehds_import']['sha256'], 0, 16)); ?>&hellip;</code></small></td>
									<td><?php echo $f['unchanged'] ? 'unchanged: free to use' : '<strong>modified: needs release</strong>'; ?></td>
									<td><a class="btn btn-xs default" href="applib/ehdsAction.php?op=import_file&file=<?php echo urlencode($f['_id']); ?>"><i class="fa fa-download"></i> Review</a></td>
								</tr>
							<?php endforeach; ?>
							<?php if (!$imports): ?><tr><td colspan="8">No imported files in permit-bound projects.</td></tr><?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		<?php endif; ?>

		<?php if ($ehdsView === 'audit'): ?>
		<div class="portlet light bordered">
			<div class="portlet-title">
				<div class="caption"><span class="caption-subject font-dark bold uppercase">Audit trail (latest 50)</span></div>
			</div>
			<div class="portlet-body">
				<table class="table table-condensed table-striped">
					<thead><tr><th>Time</th><th>Actor</th><th>Event</th><th>Details</th></tr></thead>
					<tbody>
						<?php foreach ($audit as $a): ?>
							<tr>
								<td><?php echo ehdsH(ehdsDate($a['ts'])); ?></td>
								<td><?php echo ehdsH($a['actor']); ?></td>
								<td><?php echo ehdsH($a['event']); ?></td>
								<td><small><?php echo ehdsH(json_encode($a['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></small></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php endif; ?>
	</div>
</div>
<?php require __DIR__ . "/layout_bottom.inc.php";
