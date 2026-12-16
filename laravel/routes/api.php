<?php

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});


Route::post('/callback/payment-success', function (Request $request) {
    $signature = $request->header('X-Signature');
    $content = $request->getContent();

    // get public key
    $response = Http::withHeaders([
        'Authorization' => "Bearer " . env('CHIP_API_KEY')
    ])->get("https://gate.chip-in.asia/api/v1/public_key/");
    $response_body = strval($response->body());

    $response_arr = explode('\n', $response_body, -1);
    array_shift($response_arr);
    array_pop($response_arr);
    $response_arr_flat = "";
    foreach ($response_arr as $string) {
        $response_arr_flat .= $string . "\n";
    }
    $pub_key = "-----BEGIN PUBLIC KEY-----\n" . $response_arr_flat . "-----END PUBLIC KEY-----\n";

    $is_verified = \Chip\ChipApi::verify($content, $signature, $pub_key);

    if (!$is_verified) {
        Log::warning("CALLBACK: X-Signature Mismatch");
        return response()->json([
            'error' => 'X-Signature Mismatch'
        ], 400);
    }

    return applyChipOrderStatus($request, $request->input('status'), 'CALLBACK');
});

Route::post('/webhook/payment', function (Request $request) {
    $signature = $request->header('X-Signature');
    $content = $request->getContent();
    $event = $request->input('event_type');
    $pub_key = env('CHIP_PUBLIC_KEY_FOR_WEBHOOK');

    $is_verified = \Chip\ChipApi::verify($content, $signature, $pub_key);

    if (!$is_verified) {
        Log::warning("WEBHOOK: X-Signature Mismatch");

        return response()->json([
            'error' => 'X-Signature Mismatch'
        ], 400);
    }

    return applyChipOrderStatus($request, $event, 'WEBHOOK');
});

if (!function_exists('applyChipOrderStatus')) {
    function applyChipOrderStatus(Request $request, $newStatus, string $source)
    {
        Log::info($source . ": " . $request->input('id'));
        $order = Order::where('txn_id', $request->input('id'))->first();
        if (!$order) {
            Log::warning($source . ": order not found");
            return response()->json(['error' => 'Order not found'], 404);
        }

        $reference = (string) $request->input('reference', '');
        if ($reference === '' || $reference !== (string) $order->id) {
            Log::warning($source . ": reference mismatch for order " . $order->id);
            return response()->json(['error' => 'Reference mismatch'], 400);
        }

        $brand = (string) env('CHIP_BRAND_ID', '');
        if ($brand !== '' && (string) $request->input('brand_id', '') !== $brand) {
            Log::warning($source . ": brand mismatch for order " . $order->id);
            return response()->json(['error' => 'Brand mismatch'], 400);
        }

        $allowed = ['paid', 'failed', 'error', 'pending', 'cancelled', 'purchase.paid', 'purchase.payment_failure', 'purchase.cancelled'];
        if (!is_string($newStatus) || !in_array($newStatus, $allowed, true)) {
            return response()->json(['error' => 'Invalid status'], 400);
        }

        $amount = $request->input('purchase.total');
        if ($amount === null) {
            $amount = $request->input('payment.amount');
        }
        if (!is_numeric($amount) || (int) round((float) $amount) !== (int) $order->product_price) {
            Log::warning($source . ": amount mismatch for order " . $order->id);
            return response()->json(['error' => 'Amount mismatch'], 400);
        }

        $currency = $request->input('purchase.currency');
        if ($currency === null) {
            $currency = $request->input('payment.currency');
        }
        if (!is_string($currency) || strtoupper($currency) !== strtoupper((string) ($order->currency ?: 'MYR'))) {
            Log::warning($source . ": currency mismatch for order " . $order->id);
            return response()->json(['error' => 'Currency mismatch'], 400);
        }

        $paid = ['paid', 'purchase.paid'];
        $currentPaid = in_array($order->status, $paid, true);
        $incomingPaid = in_array($newStatus, $paid, true);
        if ($currentPaid && $incomingPaid) {
            return response()->json(['status' => $source . ': OK']);
        }
        if ($currentPaid && !$incomingPaid) {
            Log::info($source . ": ignored status downgrade for order " . $order->id);
            return response()->json(['status' => $source . ': IGNORED']);
        }

        $order->status = $newStatus;
        $order->save();

        Log::info($source . ": X-Signature Ok!");
        return response()->json(['status' => $source . ': OK']);
    }
}
