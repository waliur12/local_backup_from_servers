<?php
namespace App\Services;

class EncryptionService
{
    private string $key;

    public function __construct()
    {
        $this->key = base64_decode(env('ENCRYPTION_KEY'));
        if (!is_string($this->key) || strlen($this->key) !== 32) {
            throw new \Exception("ENCRYPTION_KEY must be a 32-byte base64 encoded key.");
        }
    }

    public function encryptFile(string $sourcePath, string $destPath, int $chunkSize = 1024 * 1024): string
    {
        if (!file_exists($sourcePath)) {
            throw new \Exception("Source file not found: $sourcePath");
        }

        $cipher = 'aes-256-cbc';
        $ivLen = openssl_cipher_iv_length($cipher);
        $iv = random_bytes($ivLen);

        $in = fopen($sourcePath, 'rb');
        $out = fopen($destPath, 'wb');

        try {
            // write IV first
            fwrite($out, $iv);

            $currentIv = $iv;

            while (!feof($in)) {
                $chunk = fread($in, $chunkSize);
                if ($chunk === false || $chunk === '') break;

                $encrypted = openssl_encrypt($chunk, $cipher, $this->key, OPENSSL_RAW_DATA, $currentIv);
                if ($encrypted === false) throw new \Exception('Encryption failed');

                fwrite($out, $encrypted);
                $currentIv = substr($encrypted, -$ivLen);
            }
        } finally {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
        }

        return base64_encode($iv);
    }

    public function decryptFile(string $encryptedPath, string $outputPath, ?string $ivBase64 = null, int $chunkSize = 1024 * 1024): bool
    {
        if (!file_exists($encryptedPath)) {
            throw new \Exception("Encrypted file not found: $encryptedPath");
        }

        $cipher = 'aes-256-cbc';
        $ivLen = openssl_cipher_iv_length($cipher);

        $in = fopen($encryptedPath, 'rb');
        $out = fopen($outputPath, 'wb');

        try {
            if ($ivBase64 !== null) {
                $iv = base64_decode($ivBase64);
                // skip iv bytes in file
                fread($in, $ivLen);
                $currentIv = $iv;
            } else {
                $currentIv = fread($in, $ivLen);
            }

            // Calculate exactly how many bytes openssl_encrypt outputs for the given chunkSize
            // PKCS7 padding always adds between 1 and 16 bytes.
            $readChunkSize = $chunkSize + 16 - ($chunkSize % 16);

            while (!feof($in)) {
                $chunk = fread($in, $readChunkSize);
                if ($chunk === false || $chunk === '') break;

                $decrypted = openssl_decrypt($chunk, $cipher, $this->key, OPENSSL_RAW_DATA, $currentIv);
                if ($decrypted === false) throw new \Exception('Decryption failed');

                fwrite($out, $decrypted);
                $currentIv = substr($chunk, -$ivLen);
            }
        } finally {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
        }

        return true;
    }
}