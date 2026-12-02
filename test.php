<?php

/*
 * abot-client menggunakan CLI
 * untuk menguji apakah daftar pertanyaan-jawaaban di file data.json 
 * dapat berjalan dengan baik.
 * 
 * menjalankan: php test.php
 * 
 */

require_once "funcs.php";

$json_data = file_get_contents("data.json");
$knowledge = json_decode($json_data, true);

while(true) {
    $input = readline("Me: ");
    if(empty($input))
        continue;

    if($input === "/exit")
        exit(0);

    echo "Bot: ".get_response($input, $knowledge)."\n";
}