<?php
/**
 * eSewa Payment Gateway helper \xe2\x80\x94 ePayment API v2 (hosted checkout form).
 *
 * Design contract:
 *  - initiate(): builds a signed eSewa v2 checkout form (POST) -> form_html + fields.
 *  - verify():   the ONLY success authority \xe2\x80\x94 re-asks eSewa status API;
 *                redirect payloads are never trusted as proof of payment.
 *  - All amounts in NPR (2 decimals). Secret key lives in .env only.
 */

class EsewaPayment {

    /**
     * Build the eSewa v2 checkout form data for a booking.
     * @param int    $bookingId  Our booking id (becomes part of transaction_uuid)
     * @param float  $amountNpr  Amount in rupees (2 decimals)
     * @param string $orderName  Display name (informational only)
     * @return array ['ok'=>bool, 'form_html'=>?string, 'fields'=>?array,
     *                'transaction_uuid'=>?string, 'error'=>?string]
     */
    public static function initiate($bookingId, $amountNpr, $orderName) {
        $amount = number_format((float) $amountNpr, 2, '.', '');
        $total = $amount; // no tax/delivery/service charges for reservation fee
        // Collision-free UUID v4-like: alphanumeric + hyphen only, generated new on every attempt
        // com_create_uuid() requires the COM extension (Windows-only); fall back to random_bytes.
        if (function_exists('com_create_uuid')) {
            $uuid = 'ESEWA-' . str_replace(['{', '}', '-'], '', com_create_uuid());
        } else {
            $uuid = 'ESEWA-' . bin2hex(random_bytes(8));
        }
        // Defensive fallback if UUID contains unexpected chars:
        if (!ctype_alnum(str_replace(['-'], '', $uuid))) {
            $uuid = 'ESEWA-' . bin2hex(random_bytes(8));
        }

        $fields = [
            'amount'                   => $amount,
            'tax_amount'               => '0',
            'total_amount'             => $total,
            'transaction_uuid'         => $uuid,
            'product_code'             => ESEWA_PRODUCT_CODE,
            'product_service_charge'   => '0',
            'product_delivery_charge'  => '0',
            'success_url'              => APP_URL . '/public/payment/esewa-return.php',
            'failure_url'              => APP_URL . '/public/payment/esewa-return.php',
            'signed_field_names'       => 'total_amount,transaction_uuid,product_code',
        ];

        $secret = ESEWA_SECRET_KEY;
        if ($secret === '' || ESEWA_PRODUCT_CODE === '') {
            error_log('[EsewaPayment] missing eSewa config (ESEWA_PRODUCT_CODE/ESEWA_SECRET_KEY)');
            return ['ok' => false, 'form_html' => null, 'fields' => null,
                    'transaction_uuid' => null, 'error' => 'Payment gateway is not configured.'];
        }

        // Build signature string in the order of signed_field_names
        $signedNames = explode(',', $fields['signed_field_names']);
        $sigParts = [];
        foreach ($signedNames as $name) {
            $name = trim($name);
            if (isset($fields[$name])) {
                $sigParts[] = $name . '=' . $fields[$name];
            }
        }
        $signatureString = implode(',', $sigParts);
        $signature = base64_encode(hash_hmac('sha256', $signatureString, $secret, true));
        $fields['signature'] = $signature;

        // Auto-submitting POST form (eSewa v2 requires form POST, not GET redirect)
        $formHtml = self::buildForm(ESEWA_FORM_URL, $fields);

        return ['ok' => true, 'form_html' => $formHtml, 'fields' => $fields,
                'transaction_uuid' => $uuid, 'error' => null];
    }
    /**
     * Build an auto-submitting HTML POST form.
     */
    private static function buildForm($action, array $fields) {
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" '
                . 'value="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
        }
        return '<form id="esewa-checkout-form" action="' . $action . '" method="POST" style="display:none;">' . "\n" . $inputs . "\n" . '</form>' . "\n" . '<script>document.getElementById("esewa-checkout-form").submit();</script>' . "\n";
    }

    /**
     * Verify an eSewa callback payload server-side.
     * Re-computes the HMAC signature and cross-checks with eSewa's status API.
     * @param array $data  decoded callback data (transaction_uuid, total_amount, product_code, signature, status, ...)
     * @return array ['ok'=>bool, 'status'=>string, 'transaction_uuid'=>?string,
     *                'total_amount'=>?float, 'error'=>?string]
     */
    public static function verify(array $data) {
        $uuid = $data['transaction_uuid'] ?? '';
        $total = $data['total_amount'] ?? '';
        $productCode = $data['product_code'] ?? '';
        $signature = $data['signature'] ?? '';
        $status = $data['status'] ?? '';

        if ($uuid === '' || $total === '' || $productCode === '' || $signature === '') {
            return ['ok' => false, 'status' => 'Invalid', 'transaction_uuid' => null,
                    'total_amount' => null, 'error' => 'Incomplete callback payload.'];
        }

        // 1. Local HMAC re-computation (guard against tampered redirect payload)
        $expected = base64_encode(hash_hmac('sha256',
            'total_amount=' . $total . ',transaction_uuid=' . $uuid . ',product_code=' . $productCode,
            ESEWA_SECRET_KEY, true));
        if (!hash_equals($expected, $signature)) {
            error_log("[EsewaPayment] SIGNATURE MISMATCH uuid=$uuid");
            return ['ok' => false, 'status' => 'Invalid', 'transaction_uuid' => $uuid,
                    'total_amount' => (float) $total, 'error' => 'Invalid payment signature.'];
        }

        // 2. Lookup-as-authority: confirm with eSewa status API
        $verifyPayload = json_encode([
            'product_code'     => $productCode,
            'total_amount'     => $total,
            'transaction_uuid' => $uuid,
            'signature'        => $signature,
        ]);
        $ch = curl_init(ESEWA_STATUS_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $verifyPayload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code !== 200) {
            error_log("[EsewaPayment] status API failed: HTTP=$code err=$err");
            return ['ok' => false, 'status' => 'Unknown', 'transaction_uuid' => $uuid,
                    'total_amount' => (float) $total, 'error' => 'Payment gateway unreachable.'];
        }
        $result = json_decode($body, true);
        $gwStatus = $result['status'] ?? ($result['transaction_status'] ?? null);
        if ($gwStatus === null) {
            error_log("[EsewaPayment] unexpected status body: $body");
            return ['ok' => false, 'status' => 'Unknown', 'transaction_uuid' => $uuid,
                    'total_amount' => (float) $total, 'error' => 'Unexpected gateway response.'];
        }

        return ['ok' => true, 'status' => $gwStatus,
                'transaction_uuid' => $uuid, 'total_amount' => (float) $total,
                'error' => null];
    }
}