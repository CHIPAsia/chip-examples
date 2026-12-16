<?php

define("ROOT_URL", "https://gate.chip-in.asia");

class CHIP
{
  private static $_instance;
  private $require_empty_string_encoding = false;
  
  public static function get_instance($secret_key, $brand_id) {

    if ( self::$_instance == null ) {
      self::$_instance = new self($secret_key, $brand_id);
    }

    return self::$_instance;
  }
  
  public function __construct($private_key, $brand_id)
  {
    $this->private_key = $private_key;
    $this->brand_id    = $brand_id;
  }

  public function create_payment($params)
  {
    return $this->call('POST', '/purchases/', $params);
  }

  public function payment_methods($currency, $language)
  {
    $query = http_build_query(array(
      'brand_id' => $this->brand_id,
      'currency' => $currency,
      'language' => $language,
      'amount'   => defined('PRODUCT_PRICE_CENTS') ? PRODUCT_PRICE_CENTS : 1000,
    ));

    return $this->call('GET', "/payment_methods/?{$query}");
  }

  public function get_payment($payment_id)
  {
    $result = $this->call('GET', '/purchases/' . rawurlencode($payment_id) . '/');
    return $result;
  }

  public function was_payment_successful($payment_id)
  {
    $result = $this->get_payment($payment_id);
    return $result && $result['status'] == 'paid';
  }

  public function refund_payment($payment_id, $params)
  {
    $result = $this->call('POST', '/purchases/' . rawurlencode($payment_id) . '/refund/', $params);

    return $result;
  }

  public function public_key()
  {
    $result = $this->call('GET', "/public_key/");
    
    return $result;
  }

  public function account_balance()
  {
    $params = array(
      'brand_id' => $this->brand_id
    );

    // get initial state prior
    $initial_state = $this->require_empty_string_encoding;

    // set to true as it requires empty encoding
    $this->require_empty_string_encoding = true;

    $result = $this->call('GET', '/account/json/balance/?' . http_build_query($params));

    // restore initial state
    $this->require_empty_string_encoding = $initial_state;

    return $result;
  }

  private function call($method, $route, $params = [])
  {
    $private_key = $this->private_key;
    if (!empty($params)) {
      $params = json_encode($params);
    }

    $response = $this->request(
      $method,
      sprintf("%s/api/v1%s", ROOT_URL, $route),
      $params,
      [
        'Content-type: application/json',
        'Authorization: ' . "Bearer " . $private_key,
      ]
    );

    $result = json_decode($response, true);
    if (!$result) {
      return null;
    }

    if (!empty($result['errors'])) {
      return null;
    }

    return $result;
  }

  private function request($method, $url, $params = [], $headers = [])
  {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    
    if ($method == 'POST') {
      curl_setopt($ch, CURLOPT_POST, 1);
    }

    if ($method == 'PUT') {
      curl_setopt($ch, CURLOPT_PUT, 1);
    }

    if ($method == 'PUT' or $method == 'POST') {
      curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
    }

    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_FRESH_CONNECT, 1);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    
    // this to prevent error when account balance called
    if ($this->require_empty_string_encoding){
      curl_setopt($ch, CURLOPT_ENCODING, '');
    }

    $response = curl_exec($ch);
    
    curl_close($ch);
    
    return $response;
  }
}