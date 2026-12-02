<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

require_once "funcs.php";

$_API_KEY = "qna-st407";

$output = array(
    "timestamp" => date("Y-m-d H:i:s"),
    "message" => "Undefined",
    "input" => null,
    "response" => null
);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    $output["message"] = "Method not allowed. Use GET.";
} elseif (!isset($_GET["key"]) || !isset($_GET["input"])) {
    http_response_code(400);
    $output["message"] = "Missing required parameters: 'key' and 'input'.";
} else {
    $key = $_GET["key"];
    $input = $_GET["input"];

    if ($key !== $_API_KEY) {
        http_response_code(401);
        $output["message"] = "API Key is not valid.";
    } else {
        $knowledge = load_data("data.json");
        if ($knowledge === false || !is_array($knowledge)) {
            http_response_code(500);
            $output["message"] = "Failed to load knowledge base.";
        } else {
            $output["message"] = "OK";
            $output["input"] = $input;
            $output["response"] = get_response($input, $knowledge);
        }
    }
}

header("Content-Type: application/json; charset=utf-8");
echo json_encode($output, JSON_UNESCAPED_UNICODE);