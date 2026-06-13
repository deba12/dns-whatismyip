<?php

declare(strict_types=1);

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
} else {
    throw new RuntimeException('Composer autoload not found.');
}


use Nette\Neon\Neon;
use React\Dns\Model\Message;
use React\Dns\Model\Record;
use React\Dns\Protocol\BinaryDumper;
use React\Dns\Protocol\Parser;
use Swoole\Server;
use Swoole\Table;

$configFile = __DIR__ . '/config.neon';
if (!is_file($configFile)) {
    die("Configuration file 'config.neon' not found.\n");
}

/** @var array<string, mixed> $config */
try {
    $config = (array) Neon::decodeFile($configFile);
} catch (\Nette\Neon\Exception $e) {
    die("Error parsing configuration file '$configFile': " . $e->getMessage() . "\n");
}

/** @var array<string, mixed> $network */
$network = (array) ($config['network'] ?? []);
/** @var array<string, mixed> $security */
$security = (array) ($config['security'] ?? []);

$listenAddress = is_string($network['address'] ?? null) ? $network['address'] : '0.0.0.0';
$listenPort    = is_int($network['port'] ?? null) ? $network['port'] : 53;
$limitWindow   = is_int($security['rate_limit_window'] ?? null) ? $security['rate_limit_window'] : 1;
$limitMaxHits  = is_int($security['rate_limit_max_hits'] ?? null) ? $security['rate_limit_max_hits'] : 5;

// Shared-memory table for per-IP rate limiting; sized for up to 65k concurrent IPs
$rateLimitTable = new Table(65536);
$rateLimitTable->column('hits', Table::TYPE_INT, 4);
$rateLimitTable->column('last_time', Table::TYPE_INT, 8);
$rateLimitTable->create();

$server = new Server($listenAddress, $listenPort, SWOOLE_PROCESS, SWOOLE_SOCK_UDP);

$dnsParser = new Parser();
$dnsDumper = new BinaryDumper();

$server->on('Packet', function (Server $serv, string $data, array $clientInfo) use (
    $dnsParser,
    $dnsDumper,
    $rateLimitTable,
    $limitWindow,
    $limitMaxHits
): void {
    $clientIp    = (string) ($clientInfo['address'] ?? '');
    $clientPort  = (int)    ($clientInfo['port']    ?? 0);
    $currentTime = time();

    // --- RATE LIMITING LAYER ---
    /** @var array{hits: int, last_time: int}|false $ratelimit */
    $ratelimit = $rateLimitTable->get($clientIp);

    if ($ratelimit === false) {
        $rateLimitTable->set($clientIp, ['hits' => 1, 'last_time' => $currentTime]);
    } else {
        $lastTime = $ratelimit['last_time'];

        if (($currentTime - $lastTime) >= $limitWindow) {
            $rateLimitTable->set($clientIp, ['hits' => 1, 'last_time' => $currentTime]);
        } else {
            $newHits = $ratelimit['hits'] + 1;

            if ($newHits > $limitMaxHits) {
                // Silently drop over-limit packets to mitigate DNS amplification attacks
                return;
            }

            $rateLimitTable->set($clientIp, ['hits' => $newHits, 'last_time' => $lastTime]);
        }
    }
    // --- END RATE LIMITING LAYER ---

    try {
        $requestMessage = $dnsParser->parseMessage($data);
    } catch (Exception) {
        return;
    }

    if (empty($requestMessage->questions)) {
        return;
    }

    $askedQuestion = $requestMessage->questions[0];

    $responseMessage            = new Message();
    $responseMessage->id        = $requestMessage->id;
    $responseMessage->qr        = true;
    $responseMessage->aa        = true;
    $responseMessage->rd        = true;
    $responseMessage->questions = $requestMessage->questions;

    $isIpv6     = filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    $recordType = $isIpv6 ? Message::TYPE_AAAA : Message::TYPE_A;

    $responseMessage->answers[] = new Record(
        $askedQuestion->name,
        $recordType,
        Message::CLASS_IN,
        0,
        $clientIp
    );

    $responseBuffer = $dnsDumper->toBinary($responseMessage);
    $serv->sendto($clientIp, $clientPort, $responseBuffer);
});

echo "Swoole + Neon Protected DNS Engine successfully bound to $listenAddress:$listenPort...\n";
$server->start();
