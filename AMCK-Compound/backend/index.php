<?php
// Health check for Render and for a quick "is the backend alive?" test.
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
echo json_encode(['service' => 'AMCK Compound API', 'status' => 'ok']);
