<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/phpmailer/Exception.php';
require_once __DIR__ . '/phpmailer/PHPMailer.php';
require_once __DIR__ . '/phpmailer/SMTP.php';

/*
 * SMTP and reCAPTCHA settings live in paratha-stop-config.php, kept on the
 * server OUTSIDE the website folder (normally the cPanel home folder, next to
 * public_html) so the passwords are never web-accessible or stored in Git.
 * This script looks for it in each parent folder above this one.
 * See config/paratha-stop-config.example.php in the repository.
 */
function loadSiteConfig(): array
{
    $dir = __DIR__;
    for ($level = 0; $level < 6; $level++) {
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
        $file = $dir . '/paratha-stop-config.php';
        if (is_file($file)) {
            $config = require $file;
            if (is_array($config)) {
                return $config;
            }
        }
    }
    error_log('Paratha Stop: paratha-stop-config.php not found above ' . __DIR__);
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['message' => "We couldn't send your enquiry right now. Please try again later."]);
    exit;
}

$config = loadSiteConfig();

$smtp = array_merge([
    'port' => 587,
    'encryption' => PHPMailer::ENCRYPTION_STARTTLS,
], $config['smtp'] ?? []);

$recaptcha = array_merge([
    'minimum_score' => 0.5,
    'allowed_hostnames' => ['parathastop.co.uk', 'www.parathastop.co.uk'],
], $config['recaptcha'] ?? []);

$recipientAddress = $config['recipient']['address'] ?? 'parathastop@chef.net';
$recipientName = $config['recipient']['name'] ?? 'Paratha Stop Franchise Team';

function respond(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Read a scalar POST value as a trimmed string.
 */
function postValue(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

/**
 * Ask Google to verify a single-use reCAPTCHA v3 token.
 *
 * @return array<string, mixed>
 */
function verifyRecaptchaToken(string $token, string $secretKey): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for reCAPTCHA verification.');
    }

    $curl = curl_init('https://www.google.com/recaptcha/api/siteverify');

    if ($curl === false) {
        throw new RuntimeException('Could not initialise reCAPTCHA verification.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'secret' => $secretKey,
            'response' => $token,
        ], '', '&', PHP_QUERY_RFC3986),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);

    $response = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if ($response === false) {
        throw new RuntimeException('reCAPTCHA verification request failed: ' . $curlError);
    }

    if ($httpStatus !== 200) {
        throw new RuntimeException('reCAPTCHA verification returned HTTP ' . $httpStatus . '.');
    }

    try {
        $result = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('reCAPTCHA returned an invalid response.', 0, $exception);
    }

    if (!is_array($result)) {
        throw new RuntimeException('reCAPTCHA returned an unexpected response.');
    }

    return $result;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['message' => 'Invalid method.']);
}

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 10_000) {
    respond(413, ['message' => 'The submitted form is too large.']);
}

if (postValue('website') !== '') {
    respond(200, ['message' => 'Your enquiry has been sent.']);
}

$name = postValue('name');
$phone = postValue('phone');
$email = postValue('email');
$location = postValue('location');
$hasCapital = isset($_POST['capital']);
$allowedLocations = ['London', 'Manchester', 'Birmingham', 'Leeds', 'Glasgow', 'Edinburgh', 'Bristol', 'Other'];
$errors = [];

if ($name === '' || mb_strlen($name) > 100) {
    $errors['name'] = 'Enter your name.';
}

if (!preg_match('/^[0-9+\s().-]{7,40}$/', $phone)) {
    $errors['phone'] = 'Enter a valid contact number.';
}

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
    $errors['email'] = 'Enter a valid email address.';
}

if (!in_array($location, $allowedLocations, true)) {
    $errors['location'] = 'Choose a valid location.';
}

if ($errors !== []) {
    respond(422, [
        'message' => 'Please check the highlighted fields.',
        'errors' => $errors,
    ]);
}

$recaptchaToken = postValue('recaptcha_token');

if ($recaptchaToken === '') {
    respond(403, ['message' => 'We could not verify your submission. Please refresh the page and try again.']);
}

try {
    if (strpos($recaptcha['secret_key'], 'replace-with-') === 0) {
        throw new RuntimeException('The reCAPTCHA secret key has not been configured.');
    }

    $recaptchaResult = verifyRecaptchaToken($recaptchaToken, $recaptcha['secret_key']);
} catch (Throwable $exception) {
    error_log('Paratha Stop reCAPTCHA verification failed: ' . $exception->getMessage());

    respond(503, ['message' => 'We could not verify your submission right now. Please try again later.']);
}

$recaptchaPassed = ($recaptchaResult['success'] ?? false) === true
    && is_numeric($recaptchaResult['score'] ?? null)
    && (float) $recaptchaResult['score'] >= $recaptcha['minimum_score']
    && ($recaptchaResult['action'] ?? '') === $recaptcha['action']
    && in_array($recaptchaResult['hostname'] ?? '', $recaptcha['allowed_hostnames'], true);

if (!$recaptchaPassed) {
    $auditDetails = [
        'success' => $recaptchaResult['success'] ?? false,
        'score' => $recaptchaResult['score'] ?? null,
        'action' => $recaptchaResult['action'] ?? null,
        'hostname' => $recaptchaResult['hostname'] ?? null,
        'errors' => $recaptchaResult['error-codes'] ?? [],
    ];
    error_log('Paratha Stop reCAPTCHA rejected a submission: ' . json_encode($auditDetails));

    respond(403, ['message' => 'We could not verify your submission. Please refresh the page and try again.']);
}

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$capitalAnswer = $hasCapital ? 'Yes' : 'No';
$submittedAt = (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->format('j F Y \a\t H:i');

$htmlBody = sprintf(
    '<h1>New franchise enquiry</h1>'
    . '<table cellpadding="8" cellspacing="0" border="1" style="border-collapse:collapse">'
    . '<tr><th align="left">Name</th><td>%s</td></tr>'
    . '<tr><th align="left">Contact number</th><td>%s</td></tr>'
    . '<tr><th align="left">Email address</th><td>%s</td></tr>'
    . '<tr><th align="left">Location interested in</th><td>%s</td></tr>'
    . '<tr><th align="left">Has £70,000–£100,000 capital</th><td>%s</td></tr>'
    . '<tr><th align="left">Submitted</th><td>%s</td></tr>'
    . '</table>',
    $escape($name),
    $escape($phone),
    $escape($email),
    $escape($location),
    $capitalAnswer,
    $submittedAt
);

$textBody = implode(PHP_EOL, [
    'New franchise enquiry',
    '',
    "Name: {$name}",
    "Contact number: {$phone}",
    "Email address: {$email}",
    "Location interested in: {$location}",
    "Has £70,000–£100,000 capital: {$capitalAnswer}",
    "Submitted: {$submittedAt}",
]);

try {
    if ($smtp['host'] === 'smtp.example.com' || strpos($smtp['password'], 'replace-with-') !== false) {
        throw new RuntimeException('SMTP credentials have not been configured.');
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtp['host'];
    $mail->Port = $smtp['port'];
    $mail->SMTPAuth = true;
    $mail->Username = $smtp['username'];
    $mail->Password = $smtp['password'];
    $mail->SMTPSecure = $smtp['encryption'];
    $mail->CharSet = PHPMailer::CHARSET_UTF8;

    $mail->setFrom($smtp['from_address'], $smtp['from_name']);
    $mail->addAddress($recipientAddress, $recipientName);
    $mail->addReplyTo($email, $name);
    $mail->Subject = 'New Paratha Stop franchise enquiry';
    $mail->isHTML(true);
    $mail->Body = $htmlBody;
    $mail->AltBody = $textBody;
    $mail->send();

    respond(200, ['message' => 'Your enquiry has been sent.']);
} catch (Throwable $exception) {
    error_log('Paratha Stop franchise enquiry failed: ' . $exception->getMessage());

    respond(500, ['message' => "We couldn't send your enquiry right now. Please try again later."]);
}
