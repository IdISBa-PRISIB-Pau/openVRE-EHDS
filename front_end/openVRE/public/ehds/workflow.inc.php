<?php

// Inline SVG diagram of the EHDS workflow. The viewer's own lane is highlighted.
// Usage: ehdsWorkflowDiagram('holder' | 'hdab' | 'researcher')

function ehdsWorkflowDiagram(string $role): void
{
	$lanes = [
		'holder'     => ['label' => 'Data holder', 'y' => 10,  'color' => '#2b7a4b', 'tint' => '#e6f3ec'],
		'hdab'       => ['label' => 'HDAB',        'y' => 110, 'color' => '#1f5f8b', 'tint' => '#e3eef6'],
		'researcher' => ['label' => 'Researcher',  'y' => 210, 'color' => '#8a4f1d', 'tint' => '#f6ebe0'],
	];

	// [lane, line1, line2, line3, article]
	$steps = [
		['holder',     'Upload dataset', 'to staging area', '', 'Art. 60'],
		['holder',     'Classify the', 'variables', '(identifiers...)', 'Art. 60'],
		['hdab',       'Review variables;', 'anonymise or', 'pseudonymise', 'Art. 57(1)(b), 66'],
		['researcher', 'Apply for access', 'protocol, ethics', 'approval', 'Art. 67'],
		['hdab',       'Issue permit', '(max 10 years,', 'allowed tools)', 'Art. 68'],
		['researcher', 'Work in the', 'secure', 'environment', 'Art. 73'],
		['researcher', 'Request release', 'of results', '', 'Art. 73(2)'],
		['hdab',       'Review and', 'authorise', 'release', 'Art. 73(2)'],
		['researcher', 'Download', 'authorised', 'results', 'Art. 73(2)'],
	];

	$x0 = 100;
	$stepW = 102;
	$stepGap = 8;
	$boxH = 58;
	$laneH = 90;

	$pos = [];
	foreach ($steps as $i => $s) {
		$pos[$i] = [
			'x' => $x0 + $i * ($stepW + $stepGap),
			'y' => $lanes[$s[0]]['y'] + ($laneH - $boxH) / 2,
		];
	}
	?>
	<details open style="margin-bottom:20px">
		<summary style="cursor:pointer;font-weight:600;padding:6px 0;font-size:15px">How the EHDS workflow works</summary>
		<svg viewBox="0 0 1100 350" width="100%" role="img" aria-labelledby="ehdsWfTitle ehdsWfDesc" style="max-width:1050px;display:block;font-family:'Open Sans',Arial,sans-serif">
			<title id="ehdsWfTitle">EHDS workflow</title>
			<desc id="ehdsWfDesc">Nine steps across three roles: the data holder uploads a dataset and classifies its variables, the HDAB reviews them and anonymises or pseudonymises the data, the researcher applies for access, the HDAB issues a permit, the researcher works in the secure environment and requests release of results, the HDAB authorises the release and the researcher downloads the authorised results. The HDAB can also return a dataset to the holder.</desc>
			<defs>
				<marker id="ehdsArrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
					<path d="M0,0 L10,5 L0,10 z" fill="#555"/>
				</marker>
			</defs>

			<?php foreach ($lanes as $key => $lane):
				$active = ($key === $role); ?>
				<rect x="0" y="<?php echo $lane['y']; ?>" width="1100" height="<?php echo $laneH; ?>" rx="6" fill="<?php echo $lane['tint']; ?>" stroke="<?php echo $lane['color']; ?>" stroke-width="<?php echo $active ? 2 : 0.5; ?>"/>
				<text x="12" y="<?php echo $lane['y'] + $laneH / 2 - ($active ? 4 : 0); ?>" font-size="13" font-weight="<?php echo $active ? 700 : 600; ?>" fill="<?php echo $lane['color']; ?>" dominant-baseline="middle"><?php echo ehdsH($lane['label']); ?></text>
				<?php if ($active): ?>
					<text x="12" y="<?php echo $lane['y'] + $laneH / 2 + 14; ?>" font-size="11" fill="<?php echo $lane['color']; ?>" dominant-baseline="middle">your steps</text>
				<?php endif; ?>
			<?php endforeach; ?>

			<?php for ($i = 0; $i < count($steps) - 1; $i++):
				$x1 = $pos[$i]['x'] + $stepW;
				$y1 = $pos[$i]['y'] + $boxH / 2;
				$x2 = $pos[$i + 1]['x'];
				$y2 = $pos[$i + 1]['y'] + $boxH / 2;
				$xm = ($x1 + $x2) / 2; ?>
				<path d="M<?php echo $x1; ?>,<?php echo $y1; ?> H<?php echo $xm; ?> V<?php echo $y2; ?> H<?php echo $x2 - 1; ?>" fill="none" stroke="#555" stroke-width="1.5" marker-end="url(#ehdsArrow)"/>
			<?php endfor; ?>

			<?php foreach ($steps as $i => $s):
				$lane = $lanes[$s[0]];
				$active = ($s[0] === $role);
				$x = $pos[$i]['x'];
				$y = $pos[$i]['y'];
				$fill = $active ? $lane['color'] : '#ffffff';
				$text = $active ? '#ffffff' : '#222222'; ?>
				<g>
					<rect x="<?php echo $x; ?>" y="<?php echo $y; ?>" width="<?php echo $stepW; ?>" height="<?php echo $boxH; ?>" rx="5" fill="<?php echo $fill; ?>" stroke="<?php echo $lane['color']; ?>" stroke-width="1.5"/>
					<circle cx="<?php echo $x + 2; ?>" cy="<?php echo $y + 2; ?>" r="9" fill="#ffffff" stroke="<?php echo $lane['color']; ?>" stroke-width="1.5"/>
					<text x="<?php echo $x + 2; ?>" y="<?php echo $y + 2; ?>" font-size="10" font-weight="700" fill="<?php echo $lane['color']; ?>" text-anchor="middle" dominant-baseline="central"><?php echo $i + 1; ?></text>
					<?php $ty = $y + 17;
					foreach (array_slice($s, 1, 3) as $line):
						if ($line === '') { continue; } ?>
						<text x="<?php echo $x + $stepW / 2; ?>" y="<?php echo $ty; ?>" font-size="10.5" fill="<?php echo $text; ?>" text-anchor="middle"><?php echo ehdsH($line); ?></text>
						<?php $ty += 13;
					endforeach; ?>
					<text x="<?php echo $x + $stepW / 2; ?>" y="<?php echo $y + $boxH + 12; ?>" font-size="9" fill="#666" text-anchor="middle"><?php echo ehdsH($s[4]); ?></text>
				</g>
			<?php endforeach; ?>

			<text x="100" y="322" font-size="11" fill="#555">The HDAB can also return a dataset to the holder with the treatments it requires; the holder corrects it and resubmits.</text>
			<text x="100" y="340" font-size="11" fill="#555">Nothing leaves the secure environment without HDAB authorisation. Every step is recorded in an audit log.</text>
		</svg>
	</details>
	<?php
}
