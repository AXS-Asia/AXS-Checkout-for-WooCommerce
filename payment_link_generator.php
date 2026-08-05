<?php

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

require_once __DIR__ . '/vendor/autoload.php';

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Encryption\Algorithm\KeyEncryption\PBES2HS512A256KW;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\JWEBuilder;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\JWELoader;
use Jose\Component\Encryption\Serializer\CompactSerializer;
use Jose\Component\Encryption\Serializer\JWESerializerManager;
use Jose\Component\Core\JWK;
use Jose\Component\Encryption\Compression\CompressionMethodManager;
use Jose\Component\Encryption\Compression\Deflate;

class PaymentLinkGenerator
{
    public function generatePaymentLink(string $paymentLinkId, string $clientId, string $secretKey, array $params): string
    {
        $iterationCount = 1000;
        $payload = json_encode($params);
        $encryptedPayload = $this->encryptSensitiveData($payload, $iterationCount, $secretKey, $clientId);

        return $paymentLinkId . '?data=' . $encryptedPayload;
    }

    public function encryptSensitiveData(string $payload, int $iterationCount, string $secretKey, string $keyId): string
    {
        // Create a JWK key with base64-encoded secret
        $b64Key = rtrim(strtr(base64_encode($secretKey), '+/', '-_'), '=');

        $jwk = new JWK([
            'kty' => 'oct',
            'k' => $b64Key,
        ]);

        // Create algorithm managers
        $keyEncryptionAlgorithmManager = new AlgorithmManager([
            new PBES2HS512A256KW(16, 1000),
        ]);

        $contentEncryptionAlgorithmManager = new AlgorithmManager([
            new A256GCM(),
        ]);

        
        $compression = new CompressionMethodManager([
            new Deflate(),
        ]);


        // Create JWE Builder
        $jweBuilder = new JWEBuilder(
            $keyEncryptionAlgorithmManager,
            $contentEncryptionAlgorithmManager,
            $compression
        );

        // Prepare protected header
        $protectedHeader = [
            'alg' => 'PBES2-HS512+A256KW',
            'enc' => 'A256GCM',
            'kid' => $keyId,
            'p2c' => $iterationCount
        ];

        // Build JWE
        $jwe = $jweBuilder
            ->create()
            ->withPayload($payload)
            ->withSharedProtectedHeader($protectedHeader)
            ->addRecipient($jwk)
            ->build();

        // Serialize to compact format
        $serializer = new CompactSerializer();

        return $serializer->serialize($jwe, 0);
    }


    /**
     * Decrypt JWE token to verify the payload
     */
    public function decryptJWE(string $jweToken, string $secretKey): array
    {
        // Create a JWK key with base64-encoded secret (same as encryption)
        $b64Key = rtrim(strtr(base64_encode($secretKey), '+/', '-_'), '=');

        $jwk = new JWK([
            'kty' => 'oct',
            'k' => $b64Key,
        ]);

        // Create algorithm managers (same as encryption)
        $keyEncryptionAlgorithmManager = new AlgorithmManager([
            new PBES2HS512A256KW(16, 1000),
        ]);

        $contentEncryptionAlgorithmManager = new AlgorithmManager([
            new A256GCM(),
        ]);

        $compression = new CompressionMethodManager([
            new Deflate(),   
        ]);

        // Create JWE Decrypter
        $jweDecrypter = new JWEDecrypter(
            $keyEncryptionAlgorithmManager,
            $contentEncryptionAlgorithmManager,
            $compression
        );

        // Create serializer managers
        $serializerManager = new JWESerializerManager([
            new CompactSerializer(),
        ]);

        // Create JWE Loader
        $jweLoader = new JWELoader(
            $serializerManager,
            $jweDecrypter,
            null
        );

        try {
            // Load and decrypt the JWE token
            $jwe = $jweLoader->loadAndDecryptWithKey($jweToken, $jwk, $recipient);

            // Get the payload
            $payload = $jwe->getPayload();

            // Decode JSON payload
            $decodedPayload = json_decode($payload, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \Exception('Failed to decode JSON payload: ' . json_last_error_msg());
            }

            return [
                'success' => true,
                'payload' => $decodedPayload,
                'header' => $jwe->getSharedProtectedHeader(),
                'raw_payload' => $payload
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Extract JWE token from payment link URL
     */
    public function extractJWEFromPaymentLink(string $paymentLink): ?string
    {
        $parsedUrl = parse_url($paymentLink);

        if (!isset($parsedUrl['query'])) {
            return null;
        }

        parse_str($parsedUrl['query'], $queryParams);

        return $queryParams['data'] ?? null;
    }

    /**
     * Call the AXS Void or Refund API.
     *
     * IMPORTANT: these endpoints are called with HTTP GET (with the encrypted
     * payload in the ?data= query string), NOT POST. POST hits AXS's internal
     * auth surface and returns 401. The response body is itself a JWE which we
     * decrypt with the same secret.
     *
     * @param string $apiHost   Base host, e.g. https://merchant.uat.pay.axs.com.sg
     * @param string $operation 'void' or 'refund'
     * @param string $clientId  Merchant client ID (used as JWE kid)
     * @param string $secretKey Merchant secret (JWE shared key)
     * @param array  $params    ['originalTransactionRef' => ...] (+ 'refundAmount' in cents for refund)
     * @return array ['success' => bool, 'status' => 'SUCCESS'|'FAIL', 'reason' => string,
     *                'transactionRef' => string, 'raw' => array|null, 'error' => string]
     */
    public function voidOrRefund(string $apiHost, string $operation, string $clientId, string $secretKey, array $params): array
    {
        $operation = strtolower($operation) === 'refund' ? 'refund' : 'void';

        try {
            $payload = json_encode($params);
            $jwe = $this->encryptSensitiveData($payload, 1000, $secretKey, $clientId);

            $url = rtrim($apiHost, '/') . '/bff/api/ext/payment/' . $operation . '?data=' . rawurlencode($jwe);

            // GET, not POST — see note above.
            $response = wp_remote_get($url, array(
                'headers' => array('Accept' => '*/*'),
                'timeout' => 30,
            ));

            if (is_wp_error($response)) {
                return array('success' => false, 'error' => $response->get_error_message());
            }

            $code = wp_remote_retrieve_response_code($response);
            $body = trim((string) wp_remote_retrieve_body($response));

            if ($code === 401) {
                return array('success' => false, 'error' => 'AXS returned 401 (Bearer). Ensure the request used GET and the credentials are valid.');
            }

            if ($body === '') {
                return array('success' => false, 'error' => 'Empty response body from AXS (HTTP ' . $code . ').');
            }

            // The response body is a JWE compact string — decrypt it.
            $decrypted = $this->decryptJWE($body, $secretKey);
            if (empty($decrypted['success'])) {
                return array('success' => false, 'error' => 'Could not decrypt AXS response: ' . ($decrypted['error'] ?? 'unknown'));
            }

            $result = $decrypted['payload'];
            $status = strtoupper((string) ($result['status'] ?? ''));

            return array(
                'success'        => $status === 'SUCCESS',
                'status'         => $status,
                'reason'         => $result['reason'] ?? '',
                'transactionRef' => $result['transactionRef'] ?? '',
                'raw'            => $result,
            );
        } catch (\Throwable $e) {
            return array('success' => false, 'error' => $e->getMessage());
        }
    }
}
