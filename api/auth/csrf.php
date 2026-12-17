<?php
require_once dirname(__DIR__).'/bootstrap.php';
json_response(200,['csrf'=>csrf_token()]);
