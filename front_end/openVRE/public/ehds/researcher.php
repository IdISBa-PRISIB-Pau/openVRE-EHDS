<?php

use OpenVRE\Permission;

require __DIR__ . "/../../config/bootstrap.php";
redirectOutside();

if (!ehdsCan(Permission::RequestPermit)) {
	redirect($GLOBALS['BASEURL'] . "workspace/");
}

ehdsExpirePermits();

$ehdsTitle = "Permits & results";
$ehdsRole = "researcher";
$internalId = $_SESSION['internalUserId'];
$available = ehdsListDatasets(['state' => 'available']);
$myEmail = $_SESSION['userId'];
$ctx = ehdsContext();
$permits = ehdsListPermits(['authorisedUsers' => $myEmail]);
$datasetTitles = [];
foreach (ehdsListDatasets() as $d) {
	$datasetTitles[$d['_id']] = $d['title'];
}

// files that can be released: results in permit-bound projects, never the source datasets
$activeCodes = [];
foreach ($permits as $p) {
	if (ehdsPermitIsActive($p)) {
		$activeCodes[$p['projectCode']] = true;
	}
}
$resultFiles = [];
if ($activeCodes) {
	$cursor = $GLOBALS['filesCol']->find([
		'owner' => $internalId,
		'type' => 'file',
		'project' => ['$in' => array_keys($activeCodes)],
		'path' => ['$not' => new MongoDB\BSON\Regex('/ehds/')],
	], ['sort' => ['mtime' => -1], 'limit' => 500]);
	$resultFiles = iterator_to_array($cursor, false);
}
$releases = ehdsListReleases(['ownerInternalId' => $internalId]);
$releaseByFile = [];
foreach (array_reverse($releases) as $r) {
	foreach ($r['files'] as $f) {
		$releaseByFile[$f['fileId']] = $r;
	}
}

require __DIR__ . "/layout_top.inc.php";

?>
<div class="row">
	<div class="col-md-12">
		<div class="portlet light bordered">
			<div class="portlet-title">
				<div class="caption"><span class="caption-subject font-dark bold uppercase">My data permits</span></div>
			</div>
			<div class="portlet-body">
				<table class="table table-striped table-bordered">
					<thead>
						<tr><th>Project</th><th>Team</th><th>Datasets</th><th>Status</th><th>Valid until</th><th>HDAB decision</th><th></th></tr>
					</thead>
					<tbody>
						<?php foreach ($permits as $p): ?>
							<tr>
								<td><?php echo ehdsH($p['projectName']); ?><?php if (ehdsIsSharedPermit($p)): ?><br><small>you are: <?php echo ehdsMemberRole($p, $myEmail) === EHDS_ROLE_PI ? 'principal investigator' : 'investigator'; ?></small><?php endif; ?></td>
								<td><small><?php foreach ((array) $p['authorisedUsers'] as $member): ?><?php echo ehdsH($member); ?><?php echo $member === ($p['principalInvestigator'] ?? '') ? ' (PI)' : ''; ?><br><?php endforeach; ?></small></td>
								<td><?php echo ehdsH(implode(', ', array_map(fn($id) => $datasetTitles[$id] ?? $id, (array) $p['datasetIds']))); ?></td>
								<td><?php echo ehdsH($p['status'] === 'approved' && !ehdsPermitIsActive($p) ? 'not active' : $p['status']); ?></td>
								<td><?php echo ehdsH(ehdsDate($p['validTo'] ?? '')); ?></td>
								<td><?php echo ehdsH($p['justification'] ?? ''); ?><?php if (!empty($p['conditions'])): ?><br><small>Conditions: <?php echo ehdsH($p['conditions']); ?></small><?php endif; ?></td>
								<td>
										<?php if (ehdsPermitIsActive($p)): ?>
											<?php $inThisProject = $ctx && $ctx['permitId'] === $p['_id']; ?>
											<?php if (ehdsIsSharedPermit($p) && !$inThisProject): ?>
												<form action="applib/ehdsAction.php" method="post">
													<input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
													<input type="hidden" name="op" value="project_enter">
													<input type="hidden" name="permit_id" value="<?php echo ehdsH($p['_id']); ?>">
													<button class="btn btn-xs blue" type="submit"><i class="fa fa-sign-in"></i> Open project</button>
												</form>
											<?php elseif ((!ehdsIsSharedPermit($p) && $p['ownerInternalId'] === $internalId) || (ehdsIsSharedPermit($p) && ehdsMemberRole($p, $myEmail) === EHDS_ROLE_PI)): ?>
												<form action="applib/ehdsAction.php" method="post">
													<input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
													<input type="hidden" name="op" value="permit_attach">
													<input type="hidden" name="permit_id" value="<?php echo ehdsH($p['_id']); ?>">
													<button class="btn btn-xs green" type="submit"><?php echo empty($p['attachedAt']) ? 'Open datasets in project' : 'Refresh links'; ?></button>
												</form>
											<?php elseif (ehdsIsSharedPermit($p)): ?>
												<small>you are inside the project</small>
											<?php endif; ?>
										<?php endif; ?>
									</td>
							</tr>
						<?php endforeach; ?>
						<?php if (!$permits): ?><tr><td colspan="7">No permit applications yet.</td></tr><?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>

		<div class="portlet light bordered">
			<div class="portlet-title">
				<div class="caption"><span class="caption-subject font-dark bold uppercase">Apply for access to datasets</span></div>
			</div>
			<div class="portlet-body">
				<form action="applib/ehdsAction.php" method="post" enctype="multipart/form-data">
					<input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
					<input type="hidden" name="op" value="permit_request">
					<div class="form-group">
							<label>Research project name *</label>
							<input type="text" class="form-control" name="project_name" required>
							<p class="help-block">A shared project is created for you when the HDAB approves the permit. You become its principal investigator; the people listed below work in it with you.</p>
						</div>
						<div class="form-group"><label>Project description</label><input type="text" class="form-control" name="project_description"></div>
					<div class="form-group">
						<label>Datasets *</label>
						<?php foreach ($available as $d): ?>
							<div style="margin:6px 0"><label style="display:flex;align-items:flex-start;gap:8px;font-weight:normal;margin:0;cursor:pointer"><input type="checkbox" name="dataset_ids[]" value="<?php echo ehdsH($d['_id']); ?>" style="position:static;margin:3px 0 0 0;flex:none"> <span><?php echo ehdsH($d['title']); ?> <small>(<?php echo ehdsH($d['holderOrg']); ?>)</small> <?php echo ehdsH($d['description']); ?><?php $sum = ehdsDatasetSummary($d); if ($sum !== ''): ?><br><small class="text-muted"><?php echo ehdsH($sum); ?></small><?php endif; ?></span></label></div>
						<?php endforeach; ?>
						<?php if (!$available): ?><p>No datasets are available yet.</p><?php endif; ?>
					</div>
					<div class="form-group"><label>Detailed purpose *</label><textarea class="form-control" name="purpose" rows="4" required></textarea></div>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group"><label>Research protocol * <small>(PDF, DOC, DOCX, ODT or TXT, max 20 MB)</small></label><input type="file" class="form-control" name="protocol" accept=".pdf,.doc,.docx,.odt,.txt" required></div>
						</div>
						<div class="col-md-6">
							<div class="form-group"><label>Ethics committee approval <small>(same formats; required where national law requires an ethics assessment)</small></label><input type="file" class="form-control" name="ethics" accept=".pdf,.doc,.docx,.odt,.txt"></div>
							<div class="form-group">
								<label style="display:flex;align-items:flex-start;gap:8px;font-weight:normal;margin:0;cursor:pointer"><input type="checkbox" name="ethics_not_required" value="1" style="position:static;margin:3px 0 0 0;flex:none"> <span>No ethics assessment is required for this project under national law</span></label>
								<input type="text" class="form-control" name="ethics_reason" placeholder="Reason (required if the box is ticked)" style="margin-top:6px">
							</div>
						</div>
					</div>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group"><label>Requested end date</label><input type="date" class="form-control" name="requested_until"></div>
						</div>
						<div class="col-md-6">
							<div class="form-group"><label>Other investigators of the project (e-mails, optional)</label><input type="text" class="form-control" name="team"></div>
						</div>
					</div>
					<button type="submit" class="btn green"><i class="fa fa-paper-plane"></i> Submit application</button>
				</form>
			</div>
		</div>

		<div class="portlet light bordered">
			<div class="portlet-title">
				<div class="caption"><span class="caption-subject font-dark bold uppercase">Request release of results</span></div>
			</div>
			<div class="portlet-body">
				<p>Results cannot be downloaded until the HDAB has checked that they contain only non-personal data. A file changed after approval needs a new request.</p>
				<form action="applib/ehdsAction.php" method="post">
					<input type="hidden" name="csrf" value="<?php echo ehdsH(ehdsCsrfToken()); ?>">
					<input type="hidden" name="op" value="release_request">
					<table class="table table-striped table-bordered">
						<thead>
							<tr><th></th><th>File</th><th>Size</th><th>Release status</th><th></th></tr>
						</thead>
						<tbody>
							<?php foreach ($resultFiles as $f):
								$r = $releaseByFile[$f['_id']] ?? null;
								$abs = rtrim($GLOBALS['userDataDir'], '/') . '/' . $f['path'];
								$unchanged = false;
								if ($r) {
									foreach ($r['files'] as $rf) {
										if ($rf['fileId'] === $f['_id'] && is_file($abs) && $rf['size'] === filesize($abs) && $rf['mtime'] === filemtime($abs)) {
											$unchanged = true;
										}
									}
								}
								$status = $r ? ($unchanged ? $r['status'] : 'changed since request') : '';
									$imported = ehdsImportUnchanged($f);
									if ($imported) {
										$status = 'imported by you, unchanged: no release needed';
									}
								?>
								<tr>
									<td><input type="checkbox" name="file_ids[]" value="<?php echo ehdsH($f['_id']); ?>"></td>
									<td><?php echo ehdsH($f['path']); ?></td>
									<td><?php echo ehdsH(formatSize((int) $f['size'])); ?></td>
									<td><?php echo ehdsH($status); ?><?php if ($r && !empty($r['reviewComment'])): ?><br><small><?php echo ehdsH($r['reviewComment']); ?></small><?php endif; ?></td>
									<td>
										<?php if ($imported): ?>
												<a class="btn btn-xs green" href="workspace/workspace.php?op=downloadFile&fn=<?php echo urlencode($f['_id']); ?>"><i class="fa fa-download"></i> Download</a>
											<?php elseif ($status === 'approved' && isset($r['releasedUntil']) && $r['releasedUntil']->toDateTime()->getTimestamp() > time()): ?>
											<a class="btn btn-xs green" href="workspace/workspace.php?op=downloadFile&fn=<?php echo urlencode($f['_id']); ?>"><i class="fa fa-download"></i> Download</a>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							<?php if (!$resultFiles): ?><tr><td colspan="5">No result files in projects with an active permit.</td></tr><?php endif; ?>
						</tbody>
					</table>
					<?php if ($resultFiles): ?>
						<div class="form-group"><label>What are these files, and why do they contain no personal data? *</label><textarea class="form-control" name="justification" rows="3" required></textarea></div>
						<button type="submit" class="btn green"><i class="fa fa-paper-plane"></i> Request HDAB release</button>
					<?php endif; ?>
				</form>
			</div>
		</div>
	</div>
</div>
<?php require __DIR__ . "/layout_bottom.inc.php";
