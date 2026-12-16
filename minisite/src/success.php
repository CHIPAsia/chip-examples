<?php

require( 'api.php' );
require( 'configuration.php' );

session_start();

if ( isset( $_SESSION['payment_id'] ) ) {
  $payment_id = $_SESSION['payment_id'];
} else {
  header('Location: ' . SITE_URL );
  exit;
}

unset( $_SESSION['payment_id'] );

$chip    = CHIP::get_instance( SECRET_KEY, BRAND_ID );
$payment = $chip->get_payment( $payment_id );

if ( !is_array( $payment ) || empty( $payment['status'] ) || $payment['status'] !== 'paid' ) {
  echo 'Payment unsuccessful';
  exit;
}

// Payment successful
// Message to output below

echo 'Payment successful. Payment ID: ' . htmlspecialchars( (string) ( $payment['id'] ?? '' ), ENT_QUOTES, 'UTF-8' );