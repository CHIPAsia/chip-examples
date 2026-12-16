<?php

// API Configuration

define( 'SECRET_KEY', '' );
define( 'BRAND_ID'  , '' );

// Website Configuration

define( 'SITE_URL'        , 'https://www.yoursite.com/minisite' );
define( 'SUCCESS_REDIRECT', SITE_URL . '/src/success.php' );
define( 'FAILURE_REDIRECT', SITE_URL . '/src/failure.php' );

// Cart Configuration

// Set the price on the server so the buyer cannot change it in the form.
define( 'PRODUCT_PRICE_CENTS', 100 ); // 100 = RM 1.00
define( 'PRODUCT_NAME', 'Order #1' );