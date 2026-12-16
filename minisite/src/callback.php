<?php

require( 'api.php' );
require( 'configuration.php' );

$content = file_get_contents('php://input');
$signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? $_SERVER['HTTP_X_SIGNATURE'] : '';

if ( empty( $signature ) ) {
  http_response_code(400);
  exit;
}

$chip = CHIP::get_instance( SECRET_KEY, BRAND_ID );

$public_key = $chip->public_key();

if ( !is_string( $public_key ) || empty( $public_key ) ) {
  http_response_code( 503 );
  exit;
}

$public_key = str_replace( '\n', "\n", $public_key );

if ( openssl_verify( $content, base64_decode( $signature ), $public_key, 'sha256WithRSAEncryption' ) !== 1 ) {
  http_response_code( 403 );
  exit;
}

$payment_payload = json_decode( $content, true );
$payment_id = is_array( $payment_payload ) && isset( $payment_payload['id'] ) && is_string( $payment_payload['id'] )
  ? $payment_payload['id']
  : '';

if ( empty( $payment_id ) ) {
  http_response_code( 400 );
  exit;
}

$payment = $chip->get_payment( $payment_id );

if ( !is_array( $payment ) || empty( $payment['status'] ) || $payment['status'] !== 'paid' ) {
  http_response_code( 400 );
  exit;
}

// Payment successful
// Action to trigger below