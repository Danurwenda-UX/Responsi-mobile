<?php

require_once "funcs.php";

$json_data = file_get_contents("https://svc.yipsip.my.id/abot/data.json");
$knowledge = json_decode($json_data, true);

while(true) {
    $input = readline("Me: ");
    if(empty($input))
        continue;

    if($input === "/exit")
        exit(0);

    echo "Bot: ".get_response($input, $knowledge)."\n";
}