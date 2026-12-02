<?php

function load_data($file_name) {
	if(!file_exists($file_name)) {
        return false;
    }

    $json_data = file_get_contents($file_name);

	return json_decode($json_data, true);
}

function scoredump($input, $qna) {
	for($i = 0; $i < count($qna); $i++) {
		similar_text($input, $qna[$i]["input"], $simscore);
		echo $input." <> ".$qna[$i]["response"]."\t".$simscore."\n";
	}
}

function normalize($input) {
	$clean = trim(strtolower($input));
	$clean = preg_replace("/\s+/", "", $clean);
	$clean = str_replace(['.', ',', '?', '!'], '', $clean);
	return $clean;
}

function get_response($input, $qna) {
	$idxmax = 0;
	$scoremax = -1;
	$normalizedInput = normalize($input);

	for ($i = 0; $i < count($qna); $i++) {
		$pattern = isset($qna[$i]["input"]) ? $qna[$i]["input"] : "";
		similar_text($normalizedInput, normalize($pattern), $simscore);
		if ($simscore > $scoremax) {
			$idxmax = $i;
			$scoremax = $simscore;
		}
	}

	$responses = $qna[$idxmax]["response"];
	$selidxresp = random_int(0, count($responses) - 1);

	return $responses[$selidxresp];
}
