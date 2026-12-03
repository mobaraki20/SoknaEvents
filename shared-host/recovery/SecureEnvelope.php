<?php
declare(strict_types=1);
namespace SoknaEvents\Recovery;
use RuntimeException;use InvalidArgumentException;use Throwable;
/** Source: SoknaCafe 3cf14e109f45c6dda2d9dbedadcd6ec5ff487437 includes/maintenance.php (blob 2ab67e2d3a6103d814f1248ee51fec9d4ee26fc0). SKB1 envelope only, no cafe schema or globals. Private 0600 output and ownership-safe cleanup adapted. Not a complete backup engine. */
const MAINTENANCE_SECURE_BACKUP_FORMAT = 'sokna-secure-backup-v1';
const MAINTENANCE_SECURE_BACKUP_MAGIC = "SOKNA-SKB1\n";
const MAINTENANCE_SECURE_BACKUP_CHUNK_BYTES = 1048576;
const MAINTENANCE_SECURE_BACKUP_MAX_PLAINTEXT_BYTES = 2147483648;
const MAINTENANCE_SECURE_BACKUP_KDF_OPSLIMIT = 3;
const MAINTENANCE_SECURE_BACKUP_KDF_MEMLIMIT = 67108864;
const MAINTENANCE_SECURE_BACKUP_MIN_PASSPHRASE_CHARS = 12;
const MAINTENANCE_SECURE_BACKUP_MAX_PASSPHRASE_CHARS = 256;
const MAINTENANCE_SECURE_BACKUP_MAX_PASSPHRASE_BYTES = 2048;

function maintenance_secure_backup_supported(): bool
{
    return extension_loaded('sodium')
        && function_exists('sodium_crypto_pwhash')
        && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')
        && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_pull');
}

function maintenance_secure_backup_require_supported(): void
{
    if (!maintenance_secure_backup_supported()) {
        throw new RuntimeException('افزونه Sodium برای خروجی و بازیابی امن پشتیبان لازم است.');
    }
}

function maintenance_secure_backup_validate_passphrase(string $passphrase): void
{
    if ($passphrase === '' || str_contains($passphrase, "\0") || !preg_match('//u', $passphrase)) {
        throw new RuntimeException('رمز بازیابی شامل نویسه نامعتبر است.');
    }
    $characters = preg_match_all('/./us', $passphrase, $matches);
    $bytes = strlen($passphrase);
    if (!is_int($characters) || $characters < MAINTENANCE_SECURE_BACKUP_MIN_PASSPHRASE_CHARS) {
        throw new RuntimeException('رمز بازیابی باید حداقل ۱۲ نویسه داشته باشد.');
    }
    if ($characters > MAINTENANCE_SECURE_BACKUP_MAX_PASSPHRASE_CHARS || $bytes > MAINTENANCE_SECURE_BACKUP_MAX_PASSPHRASE_BYTES) {
        throw new RuntimeException('رمز بازیابی بیش از حد طولانی است.');
    }
}

function maintenance_secure_backup_write_all($stream, string $data): void
{
    $length = strlen($data);
    $offset = 0;
    while ($offset < $length) {
        $written = fwrite($stream, substr($data, $offset));
        if ($written === false || $written < 1) throw new RuntimeException('نوشتن فایل پشتیبان امن کامل نشد.');
        $offset += $written;
    }
}

function maintenance_secure_backup_read_exact($stream, int $length): string
{
    if ($length < 0) throw new InvalidArgumentException('طول خواندن معتبر نیست.');
    $result = '';
    while (strlen($result) < $length) {
        $chunk = fread($stream, $length - strlen($result));
        if ($chunk === false) throw new RuntimeException('خواندن فایل پشتیبان امن انجام نشد.');
        if ($chunk === '') throw new RuntimeException('فایل پشتیبان امن ناقص است.');
        $result .= $chunk;
    }
    return $result;
}

function maintenance_secure_backup_derive_key(string $passphrase, string $salt, int $opslimit, int $memlimit): string
{
    maintenance_secure_backup_require_supported();
    return sodium_crypto_pwhash(
        SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
        $passphrase,
        $salt,
        $opslimit,
        $memlimit,
        SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
    );
}

function maintenance_secure_backup_is_file(string $path): bool
{
    if (!is_file($path) || !is_readable($path)) return false;
    $handle = @fopen($path, 'rb');
    if (!$handle) return false;
    try {
        $magic = fread($handle, strlen(MAINTENANCE_SECURE_BACKUP_MAGIC));
        return is_string($magic) && hash_equals(MAINTENANCE_SECURE_BACKUP_MAGIC, $magic);
    } finally {
        fclose($handle);
    }
}

/** Encrypt one already-validated internal archive into a portable .skb container. */
function maintenance_secure_backup_encrypt_file(string $sourcePath, string $destinationPath, string $passphrase): array
{
    maintenance_secure_backup_require_supported();
    maintenance_secure_backup_validate_passphrase($passphrase);
    if (!is_file($sourcePath) || !is_readable($sourcePath)) throw new RuntimeException('فایل پشتیبان برای رمزنگاری قابل خواندن نیست.');
    $sourceSize = (int)(filesize($sourcePath) ?: 0);
    if ($sourceSize < 1 || $sourceSize > MAINTENANCE_SECURE_BACKUP_MAX_PLAINTEXT_BYTES) throw new RuntimeException('حجم فایل پشتیبان برای خروج امن معتبر نیست.');
    if (file_exists($destinationPath) || is_link($destinationPath)) throw new RuntimeException('فایل موقت خروج امن از قبل وجود دارد.');

    $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    $key = maintenance_secure_backup_derive_key($passphrase, $salt, MAINTENANCE_SECURE_BACKUP_KDF_OPSLIMIT, MAINTENANCE_SECURE_BACKUP_KDF_MEMLIMIT);
    [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
    $header = [
        'format' => MAINTENANCE_SECURE_BACKUP_FORMAT,
        'format_version' => 1,
        'cipher' => 'xchacha20poly1305-secretstream',
        'kdf' => 'argon2id13',
        'kdf_opslimit' => MAINTENANCE_SECURE_BACKUP_KDF_OPSLIMIT,
        'kdf_memlimit' => MAINTENANCE_SECURE_BACKUP_KDF_MEMLIMIT,
        'salt_b64' => base64_encode($salt),
        'stream_header_b64' => base64_encode($streamHeader),
        'chunk_bytes' => MAINTENANCE_SECURE_BACKUP_CHUNK_BYTES,
        'source_size' => $sourceSize,
        'created_at' => gmdate('Y-m-d\\TH:i:s\\Z'),
    ];
    $headerJson = json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($headerJson) > 65535) throw new RuntimeException('سرآیند پشتیبان امن معتبر نیست.');
    $aad = MAINTENANCE_SECURE_BACKUP_MAGIC . $headerJson;

    $input = fopen($sourcePath, 'rb');
    $mask=umask(0077);try{$output = @fopen($destinationPath, 'xb');}finally{umask($mask);}
    if (!$input || !$output) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) { fclose($output); @unlink($destinationPath); }
        sodium_memzero($key);
        sodium_memzero($state);
        throw new RuntimeException('فایل موقت پشتیبان امن ساخته نشد.');
    }

    try {
        maintenance_secure_backup_write_all($output, MAINTENANCE_SECURE_BACKUP_MAGIC);
        maintenance_secure_backup_write_all($output, pack('N', strlen($headerJson)));
        maintenance_secure_backup_write_all($output, $headerJson);
        $remaining = $sourceSize;
        while ($remaining > 0) {
            $plainLength = min(MAINTENANCE_SECURE_BACKUP_CHUNK_BYTES, $remaining);
            $plain = maintenance_secure_backup_read_exact($input, $plainLength);
            $remaining -= $plainLength;
            $tag = $remaining === 0
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, $aad, $tag);
            maintenance_secure_backup_write_all($output, pack('N', strlen($cipher)));
            maintenance_secure_backup_write_all($output, $cipher);
        }
        if (!fflush($output) || !fsync($output)) throw new RuntimeException('نوشتن پایدار فایل پشتیبان کامل نشد.');
    } catch (Throwable $e) {
        fclose($input);
        fclose($output);
        @unlink($destinationPath);
        sodium_memzero($key);
        sodium_memzero($state);
        throw $e;
    }
    fclose($input);
    fclose($output);
    @chmod($destinationPath, 0600);
    sodium_memzero($key);
    sodium_memzero($state);
    return [
        'format' => MAINTENANCE_SECURE_BACKUP_FORMAT,
        'path' => $destinationPath,
        'size' => (int)(filesize($destinationPath) ?: 0),
        'sha256' => hash_file('sha256', $destinationPath) ?: '',
    ];
}

/** Decrypt a .skb envelope. Authentication must complete before the archive is trusted. */
function maintenance_secure_backup_decrypt_file(string $sourcePath, string $destinationPath, string $passphrase): array
{
    maintenance_secure_backup_require_supported();
    maintenance_secure_backup_validate_passphrase($passphrase);
    if (!is_file($sourcePath) || !is_readable($sourcePath)) throw new RuntimeException('فایل پشتیبان امن قابل خواندن نیست.');
    $encryptedSize = (int)(filesize($sourcePath) ?: 0);
    $maxEncrypted = MAINTENANCE_SECURE_BACKUP_MAX_PLAINTEXT_BYTES + (4 * 1024 * 1024);
    if ($encryptedSize < strlen(MAINTENANCE_SECURE_BACKUP_MAGIC) + 4 || $encryptedSize > $maxEncrypted) throw new RuntimeException('حجم فایل پشتیبان امن معتبر نیست.');
    if (file_exists($destinationPath) || is_link($destinationPath)) throw new RuntimeException('فایل موقت بازیابی از قبل وجود دارد.');

    $input = fopen($sourcePath, 'rb');
    if (!$input) throw new RuntimeException('فایل پشتیبان امن باز نشد.');
    $output = null;
    $created = false;
    $key = null;
    $state = null;
    try {
        $magic = maintenance_secure_backup_read_exact($input, strlen(MAINTENANCE_SECURE_BACKUP_MAGIC));
        if (!hash_equals(MAINTENANCE_SECURE_BACKUP_MAGIC, $magic)) throw new RuntimeException('قالب فایل پشتیبان امن شناخته‌شده نیست.');
        $headerLengthRaw = maintenance_secure_backup_read_exact($input, 4);
        $headerLength = unpack('Nlength', $headerLengthRaw)['length'] ?? 0;
        if (!is_int($headerLength) || $headerLength < 2 || $headerLength > 65535) throw new RuntimeException('سرآیند فایل پشتیبان امن معتبر نیست.');
        $headerJson = maintenance_secure_backup_read_exact($input, $headerLength);
        $header = json_decode($headerJson, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($header)
            || ($header['format'] ?? '') !== MAINTENANCE_SECURE_BACKUP_FORMAT
            || ($header['format_version'] ?? null) !== 1
            || ($header['cipher'] ?? '') !== 'xchacha20poly1305-secretstream'
            || ($header['kdf'] ?? '') !== 'argon2id13'
            || (int)($header['kdf_opslimit'] ?? 0) !== MAINTENANCE_SECURE_BACKUP_KDF_OPSLIMIT
            || (int)($header['kdf_memlimit'] ?? 0) !== MAINTENANCE_SECURE_BACKUP_KDF_MEMLIMIT
            || (int)($header['chunk_bytes'] ?? 0) !== MAINTENANCE_SECURE_BACKUP_CHUNK_BYTES) {
            throw new RuntimeException('پارامترهای فایل پشتیبان امن پشتیبانی نمی‌شوند.');
        }
        $sourceSize = (int)($header['source_size'] ?? 0);
        if ($sourceSize < 1 || $sourceSize > MAINTENANCE_SECURE_BACKUP_MAX_PLAINTEXT_BYTES) throw new RuntimeException('اندازه اصلی پشتیبان امن معتبر نیست.');
        $salt = base64_decode((string)($header['salt_b64'] ?? ''), true);
        $streamHeader = base64_decode((string)($header['stream_header_b64'] ?? ''), true);
        if (!is_string($salt) || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES
            || !is_string($streamHeader) || strlen($streamHeader) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new RuntimeException('پارامترهای رمزنگاری پشتیبان امن معتبر نیستند.');
        }
        $key = maintenance_secure_backup_derive_key($passphrase, $salt, MAINTENANCE_SECURE_BACKUP_KDF_OPSLIMIT, MAINTENANCE_SECURE_BACKUP_KDF_MEMLIMIT);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $key);
        $aad = MAINTENANCE_SECURE_BACKUP_MAGIC . $headerJson;
        $mask=umask(0077);try{$output = @fopen($destinationPath, 'xb');}finally{umask($mask);}
        if (!$output) throw new RuntimeException('فضای موقت برای بازیابی امن ساخته نشد.');
        $created = true;

        $plainBytes = 0;
        $sawFinal = false;
        while (!$sawFinal) {
            $lengthRaw = fread($input, 4);
            if ($lengthRaw === false) throw new RuntimeException('خواندن قاب پشتیبان امن انجام نشد.');
            if ($lengthRaw === '') throw new RuntimeException('پشتیبان امن پیش از قاب نهایی تمام شده است.');
            if (strlen($lengthRaw) < 4) $lengthRaw .= maintenance_secure_backup_read_exact($input, 4 - strlen($lengthRaw));
            $cipherLength = unpack('Nlength', $lengthRaw)['length'] ?? 0;
            $maxCipher = MAINTENANCE_SECURE_BACKUP_CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            if (!is_int($cipherLength) || $cipherLength < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $cipherLength > $maxCipher) {
                throw new RuntimeException('اندازه قاب پشتیبان امن معتبر نیست.');
            }
            $cipher = maintenance_secure_backup_read_exact($input, $cipherLength);
            $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $aad);
            if ($pulled === false) throw new RuntimeException('رمز بازیابی نادرست است یا فایل پشتیبان دست‌کاری شده است.');
            [$plain, $tag] = $pulled;
            if (!in_array($tag, [SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL], true)) {
                throw new RuntimeException('قاب پشتیبان امن نوع پشتیبانی‌نشده دارد.');
            }
            $plainBytes += strlen($plain);
            if ($plainBytes > $sourceSize || $plainBytes > MAINTENANCE_SECURE_BACKUP_MAX_PLAINTEXT_BYTES) throw new RuntimeException('اندازه بازیابی‌شده از حد اعلام‌شده بیشتر است.');
            maintenance_secure_backup_write_all($output, $plain);
            $sawFinal = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }
        if ($plainBytes !== $sourceSize) throw new RuntimeException('اندازه فایل بازیابی‌شده با سرآیند پشتیبان یکسان نیست.');
        $trailing = fread($input, 1);
        if ($trailing === false) throw new RuntimeException('خواندن پایان فایل پشتیبان امن انجام نشد.');
        if ($trailing !== '') throw new RuntimeException('فایل پشتیبان امن پس از قاب نهایی داده اضافه دارد.');
        if (!fflush($output) || !fsync($output)) throw new RuntimeException('نوشتن پایدار فایل پشتیبان کامل نشد.');
        fclose($output);
        $output = null;
        fclose($input);
        @chmod($destinationPath, 0600);
        if (is_string($key)) sodium_memzero($key);
        if (is_string($state)) sodium_memzero($state);
        return [
            'format' => MAINTENANCE_SECURE_BACKUP_FORMAT,
            'path' => $destinationPath,
            'size' => $plainBytes,
            'sha256' => hash_file('sha256', $destinationPath) ?: '',
        ];
    } catch (Throwable $e) {
        if (is_resource($output)) fclose($output);
        if (is_resource($input)) fclose($input);
        if ($created) @unlink($destinationPath);
        if (is_string($key)) sodium_memzero($key);
        if (is_string($state)) sodium_memzero($state);
        if ($e instanceof RuntimeException) throw $e;
        throw new RuntimeException('بازکردن پشتیبان امن انجام نشد؛ رمز یا سلامت فایل را بررسی کنید.', 0, $e);
    }
}

