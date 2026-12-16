<?php

require( 'api.php' );
require( 'configuration.php' );

$name  = isset( $_POST['name'] ) ? trim( $_POST['name'] ) : '';
$email = isset( $_POST['email'] ) ? trim( $_POST['email'] ) : '';

if ( '' === $name || !filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
  http_response_code( 400 );
  exit( 'Invalid input' );
}

$price = (int) PRODUCT_PRICE_CENTS;

if ( $price <= 0 ) {
  http_response_code( 500 );
  exit;
}

$params = array(
  'success_callback' => SITE_URL . '/src/callback.php',
  'success_redirect' => SUCCESS_REDIRECT,
  'failure_redirect' => FAILURE_REDIRECT,
  'cancel_redirect'  => FAILURE_REDIRECT,
  'send_receipt'     => true,
  'creator_agent'    => 'Minisite',
  'brand_id'         => BRAND_ID,
  // 'reference'        => 'Reference',

  'purchase' =>  array(
    'timezone' => 'Asia/Kuala_Lumpur',
    'currency' => 'MYR',
    'products' => array(
      array(
        'name'  => PRODUCT_NAME,
        'price' => $price,
      ),
    ),
  ),

  'client' => array(
    'email'     => $email,
    'full_name' => substr( $name, 0, 128 ),
  ),
);

$chip    = CHIP::get_instance( SECRET_KEY, BRAND_ID );
$payment = $chip->create_payment( $params );

if ( !is_array( $payment ) || empty( $payment['id'] ) || empty( $payment['checkout_url'] ) ) {
  error_log( 'create payment failed. message: ' . print_r( $payment, true ) );
  http_response_code( 502 );
  exit;
}

session_start();

$_SESSION['payment_id'] = $payment['id'];

header('Location: ' . $payment['checkout_url']);
exit;
