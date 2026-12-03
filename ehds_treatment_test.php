<?php
require __DIR__ . '/front_end/openVRE/public/phplib/ehds_treatment.inc.php';
$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? "ok   " : "FAIL ") . $msg . "\n"; if (!$ok) $fail++; }

$dir = sys_get_temp_dir() . '/ehdstest' . getmypid(); mkdir($dir);
$csv = "\xEF\xBB\xBFpatient_id,name,age,postcode,birth,diagnosis,city\n";
$data = [
 ['P001','Anna Puig',34,'07001','1990-03-14','J45','Palma'],
 ['P002','Joan Mas',37,'07002','1987-11-02','J45','Palma'],
 ['P003','Maria Roca',31,'07001','1993-01-20','E11','Palma'],
 ['P004','Pere Ferrer',62,'07800','1962-07-09','I10','Ibiza'],
 ['P005','Laura Vidal',67,'07800','1957-05-30','I10','Ibiza'],
 ['P006','Toni Serra',64,'07801','1960-12-01','E11','Ibiza'],
 ['P007','Rita "Pepa" Cano',29,'07001','1995-08-08','C50','Rare town, X'],
];
foreach ($data as $r) { $csv .= implode(',', array_map(fn($v) => preg_match('/[",]/', (string)$v) ? '"' . str_replace('"','""',$v) . '"' : $v, $r)) . "\n"; }
file_put_contents("$dir/in.csv", $csv);

check(ehdsTableColumns("$dir/in.csv") === ['patient_id','name','age','postcode','birth','diagnosis','city'], 'columns read, BOM removed');
check(ehdsDetectDelimiter("$dir/in.csv") === ',', 'delimiter detected');
check(ehdsIsTabularName('a.CSV') && !ehdsIsTabularName('a.pdf'), 'tabular names');

$qi = ['age','postcode','birth'];
$k0 = ehdsKAnonymity("$dir/in.csv", $qi);
check($k0['rows'] === 7 && $k0['k'] === 1, 'k before is 1 (' . json_encode($k0) . ')');

$spec = [
 'patient_id' => ehdsNormaliseTreatment('patient_id','pseudonymise',''),
 'name' => ehdsNormaliseTreatment('name','drop',''),
 'age' => ehdsNormaliseTreatment('age','generalise_number','10'),
 'postcode' => ehdsNormaliseTreatment('postcode','truncate','3'),
 'birth' => ehdsNormaliseTreatment('birth','generalise_date','year'),
 'city' => ehdsNormaliseTreatment('city','suppress_rare','2'),
];
$prev = ehdsApplyTreatments("$dir/in.csv", null, $spec, 'secret', $qi);
check(!file_exists("$dir/out.csv"), 'preview writes nothing');
$rep = ehdsApplyTreatments("$dir/in.csv", "$dir/out.csv", $spec, 'secret', $qi);
check($rep['rows'] === 7 && $rep['dropped'] === ['name'], 'report rows and dropped');
check($prev['kAfter'] === $rep['kAfter'], 'preview equals real k after');
echo json_encode($rep['kAfter']), "\n";

$out = file("$dir/out.csv", FILE_IGNORE_NEW_LINES);
echo implode("\n", $out), "\n";
check($out[0] === 'patient_id,age,postcode,birth,diagnosis,city', 'header without dropped column');
check(strpos($csv_out = implode("\n", $out), 'Anna') === false, 'no names in output');
check(strpos($out[1], 'P001') === false && $out[1][0] === 'P', 'id pseudonymised');
check(explode(',', $out[1])[1] === '30-39', 'age band 30-39');
check(explode(',', $out[1])[2] === '070', 'postcode truncated');
check(explode(',', $out[1])[3] === '1990', 'birth year');
check(substr_count($csv_out, 'OTHER') === 1, 'rare city grouped');
check($rep['kAfter']['k'] === 1, 'birth year still identifies each row, so k stays 1 and is reported honestly');
$spec2 = $spec;
$spec2['birth'] = ehdsNormaliseTreatment('birth','drop','');
$spec2['age'] = ehdsNormaliseTreatment('age','generalise_number','20');
$rep2 = ehdsApplyTreatments("$dir/in.csv", "$dir/out4.csv", $spec2, 'secret', $qi);
check($rep2['kAfter']['k'] === 3 && $rep2['kAfter']['k'] > $k0['k'], 'dropping birth and wider age bands raises k to 3 (' . json_encode($rep2['kAfter']) . ')');
check($rep2['kAfter']['below_k_rows'] === 7, 'all rows still below the default threshold of 5');

$again = ehdsApplyTreatments("$dir/in.csv", "$dir/out2.csv", $spec, 'secret', $qi);
check(file_get_contents("$dir/out.csv") === file_get_contents("$dir/out2.csv"), 'deterministic with the same key');
ehdsApplyTreatments("$dir/in.csv", "$dir/out3.csv", $spec, 'other', $qi);
check(file_get_contents("$dir/out.csv") !== file_get_contents("$dir/out3.csv"), 'different key, different pseudonyms');

foreach ([['age','generalise_number','0'],['x','generalise_date','day'],['x','truncate','abc'],['x','nope','']] as $bad) {
  try { ehdsNormaliseTreatment(...$bad); check(false, "rejects $bad[1] $bad[2]"); } catch (UnexpectedValueException $e) { check(true, "rejects $bad[1] $bad[2]"); }
}
try { ehdsApplyTreatments("$dir/in.csv", null, ['nope' => ['method'=>'drop','param'=>null]], 'k'); check(false,'unknown column'); } catch (UnexpectedValueException $e) { check(true,'unknown column rejected'); }

file_put_contents("$dir/t.tsv", "a\tb\n1\t2\n3\t4\n");
check(ehdsDetectDelimiter("$dir/t.tsv") === "\t" && ehdsTableColumns("$dir/t.tsv") === ['a','b'], 'tsv');
array_map('unlink', glob("$dir/*")); rmdir($dir);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
