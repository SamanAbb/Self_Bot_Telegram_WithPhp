<?php
declare(strict_types=1);

require 'vendor/autoload.php';

use danog\MadelineProto\SimpleEventHandler;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\AppInfo;
use danog\MadelineProto\Settings\Connection;
use danog\MadelineProto\Settings\Logger as LoggerSettings;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use danog\MadelineProto\EventHandler\Attributes\Handler;
use danog\MadelineProto\EventHandler\Attributes\Cron;
use danog\MadelineProto\EventHandler\Channel\ChannelParticipant;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\EventHandler\Message\Entities\MentionName;
use danog\MadelineProto\EventHandler\Participant\Banned;
use danog\MadelineProto\ParseMode;
use danog\MadelineProto\RPCError\FloodWaitError;
use Amp\Process\Process;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Socket\Socks5SocketConnector;

$configFile = __DIR__ . '/config.php';
$config = file_exists($configFile) ? (array)(require $configFile) : [];
$config += [
    'api_id'        => 0,
    'api_hash'      => '',
    'groq_key'      => '',
    'proxy_enabled' => PHP_OS_FAMILY === 'Windows',
    'proxy_host'    => '127.0.0.1',
    'proxy_port'    => 10808,
];

$connection = new Connection();
if (!empty($config['proxy_enabled'])) {
    $connection = $connection->addProxy(SocksProxy::class, [
        'address' => $config['proxy_host'],
        'port'    => (int)$config['proxy_port'],
    ]);
}

$settings = (new Settings)
    ->setAppInfo(
        (new AppInfo)
            ->setApiId($config['api_id'])
            ->setApiHash($config['api_hash'])
    )
    ->setConnection($connection)
    ->setLogger(
        (new LoggerSettings)
            ->setType(Logger::LOGGER_ECHO)
            ->setLevel(Logger::WARNING)
    );


class SelfBotHandler extends SimpleEventHandler
{
    private const BAN_FILE         = __DIR__ . '/gpt_bans.json';
    private const SPAM_FILE        = __DIR__ . '/gpt_spam.json';
    private const REPLY_FILE       = __DIR__ . '/gpt_replies.json';
    private const SCAM_FILE        = __DIR__ . '/scammers.json';
    private const WARN_FILE        = __DIR__ . '/warns.json';
    private const REP_FILE         = __DIR__ . '/reps.json';
    private const GROUP_TEXTS_FILE = __DIR__ . '/group_texts.json';
    private const BADWORDS_FILE       = __DIR__ . '/badwords.json';
    private const ADMIN_LOG_FILE      = __DIR__ . '/admin_logs.json';
    private const PERM_FILE           = __DIR__ . '/perms.json';
    private const ALLOWED_GROUPS_FILE = __DIR__ . '/allowed_groups.json';
    private const AUTODEL_FILE        = __DIR__ . '/autodelete.json';
    private const SLEEP_FILE          = __DIR__ . '/sleep_state.json';
    private const PRICE_CONFIG_FILE   = __DIR__ . '/price_config.json';
    private const BASE_BIO            = 'Understand beyond the surface.....';

    private const DEFAULT_AUTODEL_BOT_IDS = [7751820911];
    private const SLEEP_COOLDOWN_SEC      = 1800;
    private const SLEEP_REPLY_TEXT        = 'سامان فعلا خوابه، به محض بیدار شدنش جوابتو میده، یاحق پهلوون.';

    private const SPAM_LIMIT       = 3;
    private const SPAM_WINDOW      = 30;
    private const MAX_WARNS        = 3;
    private const ANTISPAM_LIMIT   = 12;
    private const ANTISPAM_WINDOW  = 10;
    private const ANTIRAID_LIMIT   = 3;
    private const ANTIRAID_WINDOW  = 30;

    private const TYPING_BLOCKED_CHATS = [
        -1001863020609,
        -1002289674578,
        -1002251375135,
        -1003923559161,
        -1001851249928,
        -1002686973191,
    ];

    private array $frames = ['🌑', '🌒', '🌓', '🌔', '🌕', '🌖', '🌗', '🌘'];
    private int $frameIndex = 0;
    private string $lastBio = '';
    private bool $autoBioEnabled = false;
    private bool $autoTypingEnabled = false;
    private bool $antiSpamEnabled = true;
    private bool $antiRaidEnabled = true;
    private array $scamAlertCooldown = [];
    private array $antiSpamTracker = [];
    private array $antiSpamStages = [];
    private array $antiRaidTracker = [];
    private array $adminCache = [];
    private array $digiBotCache = [];
    private array $sleepCooldown = [];
    private array $heavyCooldown = [];
    private int $activeHeavyJobs = 0;
    private array $priceCache = [];
    private array $proxyState = ['alive' => null, 'at' => 0];   // last SOCKS proxy check
    private array $typingActive = [];   // chatId => unix time until which a typing loop is running

    // Chain-word game state, keyed by chatId. In-memory only.
    private array $games = [];

    // Message IDs the game module itself has sent, per chat — used to
    // filter out self-echo so the bot never mistakes its own
    // announcements/replies for a player's answer.
    private array $gameOwnMsgIds = [];

    // Word → bool cache of the AI dictionary check used by the game.
    private array $gameWordCache = [];

    private ?HttpClient $proxiedHttpClient = null;
    private ?HttpClient $directHttpClient = null;

    // ==========================================================
    // HTTP via proxy
    // ==========================================================
    private function getProxiedHttpClient(): HttpClient
    {
        if ($this->proxiedHttpClient === null) {
            global $config;
            $host = $config['proxy_host'] ?? '127.0.0.1';
            $port = $config['proxy_port'] ?? 10808;

            $socksConnector    = new Socks5SocketConnector("{$host}:{$port}");
            $connectionFactory = new DefaultConnectionFactory($socksConnector);
            $pool              = new UnlimitedConnectionPool($connectionFactory);

            $this->proxiedHttpClient = (new HttpClientBuilder())
                ->usingPool($pool)
                ->build();
        }
        return $this->proxiedHttpClient;
    }

    private function isProxyEnabled(): bool
    {
        global $config;
        return !empty($config['proxy_enabled']);
    }

    private function httpPostViaProxy(string $url, array $headers, string $body): string
    {
        $request = new Request($url, 'POST');
        $request->setTransferTimeout(90);
        $request->setInactivityTimeout(90);
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $request->setHeader($name, $value);
        }
        $request->setBody($body);

        $client = $this->isProxyEnabled() ? $this->getProxiedHttpClient() : $this->getDirectHttpClient();
        $response = $client->request($request);
        $responseBody = $response->getBody()->buffer();

        if ($response->getStatus() >= 400) {
            throw new \RuntimeException("HTTP {$response->getStatus()}: " . mb_substr(trim(strip_tags($responseBody)), 0, 200, 'UTF-8'));
        }
        return $responseBody;
    }

    private function getDirectHttpClient(): HttpClient
    {
        if ($this->directHttpClient === null) {
            $this->directHttpClient = HttpClientBuilder::buildDefault();
        }
        return $this->directHttpClient;
    }

    private function httpGet(string $url, array $headers = [], bool $useProxy = true, float $timeout = 60): string
    {
        $request = new Request($url, 'GET');
        $request->setTransferTimeout($timeout);
        $request->setInactivityTimeout($timeout);
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $request->setHeader($name, $value);
        }

        $client = $useProxy ? $this->getProxiedHttpClient() : $this->getDirectHttpClient();
        $response = $client->request($request);
        $responseBody = $response->getBody()->buffer();

        if ($response->getStatus() >= 400) {
            throw new \RuntimeException("HTTP {$response->getStatus()}: " . mb_substr(trim(strip_tags($responseBody)), 0, 200, 'UTF-8'));
        }
        return $responseBody;
    }

    private function httpGetDirect(string $url, array $headers = []): string
    {
        return $this->httpGet($url, $headers, false);
    }

    private function httpGetViaProxy(string $url, array $headers = []): string
    {
        return $this->httpGet($url, $headers, $this->isProxyEnabled());
    }

    private function downloadViaProxy(string $url, string $destPath, array $headers = []): void
    {
        $request = new Request($url, 'GET');
        $request->setTransferTimeout(60);
        $request->setInactivityTimeout(60);
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $request->setHeader($name, $value);
        }

        $client = $this->isProxyEnabled() ? $this->getProxiedHttpClient() : $this->getDirectHttpClient();
        $response = $client->request($request);
        $data = $response->getBody()->buffer();

        if ($response->getStatus() >= 400) {
            throw new \RuntimeException("HTTP {$response->getStatus()} while downloading file");
        }
        \Amp\File\write($destPath, $data);
    }

    // ==========================================================
    // Helpers
    // ==========================================================
    private function readJson(string $file): array
    {
        if (!file_exists($file)) return [];
        $data = json_decode(\Amp\File\read($file), true);
        return is_array($data) ? $data : [];
    }

    private function writeJson(string $file, array $data): void
    {
        // write to a temp file, then rename → a crash/concurrent write can't leave half a JSON file
        $tmp = $file . '.tmp';
        \Amp\File\write($tmp, json_encode($data, JSON_UNESCAPED_UNICODE));
        \Amp\File\move($tmp, $file);
        @chmod($file, 0600);
    }

    private function getUserPermission(int $userId): int
    {
        $ownerId = (int)($this->getSelf()['id'] ?? 0);
        if ($ownerId > 0 && $userId === $ownerId) return 1;
        $perms = $this->readJson(self::PERM_FILE);
        $level = (int)($perms[(string)$userId] ?? 0);
        return ($level >= 1 && $level <= 4) ? $level : 0;
    }

    private function requiredPermissionLevel(string $command): int
    {
        // Level 1: full group moderation and configuration.
        if (in_array($command, ['ban', 'unban', 'mute', 'unmute', 'setrules', 'setvaset', 'delvaset', 'addbad', 'delbad', 'badwords', 'antispam', 'antiraid', 'loga'], true)) return 1;
        // Level 2: user moderation, reputation and scam-list maintenance.
        if (in_array($command, ['warn', 'unwarn', 'clearwarns', 'scam', 'unscam', 'rep', 'unrep', 'negrep'], true)) return 2;
        // Level 3: limited moderation / viewing warning records.
        if ($command === 'warns') return 3;
        return 4;
    }

    private function handleDelPermCommand(Message $message, string $text): void
    {
        $arg      = trim(substr(trim($text), strlen('.delperm')));
        $targetId = null;

        $reply = $message->getReply(Message::class);
        if ($reply !== null && $reply->senderId !== null) {
            $targetId = (int)$reply->senderId;
        } elseif ($arg !== '') {
            if (ctype_digit($arg)) {
                $targetId = (int)$arg;
            } else {
                try {
                    $info = $this->getInfo($arg);
                    $id   = $info['User']['id'] ?? $info['bot_api_id'] ?? null;
                    if (is_numeric($id)) $targetId = (int)$id;
                } catch (\Throwable $e) {
                    // unknown username
                }
            }
        }

        if ($targetId === null || $targetId <= 0) {
            $this->sendHtmlReply($message, '<b>روش استفاده:</b> روی پیام کاربر ریپلای کن و <code>.delperm</code> بفرست، یا <code>.delperm @username</code> / <code>.delperm 123456789</code>');
            return;
        }

        $ownerId = (int)($this->getSelf()['id'] ?? 0);
        if ($targetId === $ownerId) {
            $this->replyBold($message, '❌ سطح دسترسی مالک قابل تغییر نیست.');
            return;
        }

        $perms = $this->readJson(self::PERM_FILE);
        if (!isset($perms[(string)$targetId])) {
            $this->replyBold($message, "ℹ️ کاربر {$targetId} سطح دسترسی ثبت‌شده‌ای ندارد.");
            return;
        }

        $old = (int)$perms[(string)$targetId];
        unset($perms[(string)$targetId]);
        $this->writeJson(self::PERM_FILE, $perms);
        $this->replyBold($message, "✅ سطح دسترسی ({$old}) کاربر {$targetId} حذف شد.");
    }

    private function handlePermsListCommand(Message $message): void
    {
        $perms   = $this->readJson(self::PERM_FILE);
        $byLevel = [1 => [], 2 => [], 3 => [], 4 => []];
        foreach ($perms as $id => $level) {
            $level = (int)$level;
            if (isset($byLevel[$level])) $byLevel[$level][] = (string)$id;
        }

        $out = "<b>سطح‌های دسترسی</b>\n--------------------------------\n";
        foreach ($byLevel as $level => $ids) {
            $out .= "<b>سطح {$level}:</b> ";
            if ($ids === []) {
                $out .= "—\n";
                continue;
            }
            $items = [];
            foreach ($ids as $id) {
                $items[] = htmlspecialchars($this->getUserName((int)$id), ENT_QUOTES) . " (<code>{$id}</code>)";
            }
            $out .= implode('، ', $items) . "\n";
        }
        $out .= "--------------------------------\n" .
                "سطح ۱: بن/میوت، قوانین، واسطه، کلمات ممنوع، آنتی‌اسپم\n" .
                "سطح ۲: اخطار، تبر، اعتبار مثبت/منفی (0 تا 5)\n" .
                "سطح ۳: دیدن اخطارها\n" .
                "تنظیم: <code>.setperm 1-4</code> (ریپلای) • حذف: <code>.delperm</code>";
        $this->sendHtmlReply($message, $out);
    }

    private function handleSetPermCommand(Message $message, string $text): void
    {
        if (!preg_match('/^\.setperm\s+([1-4])$/i', trim($text), $m)) {
            $this->sendHtmlReply($message, '<b>روش استفاده:</b> روی پیام کاربر ریپلای کن و یکی از این دستورها را بفرست: <code>.setperm 1</code> تا <code>.setperm 4</code>');
            return;
        }
        $reply = $message->getReply(Message::class);
        if ($reply === null || $reply->senderId === null) {
            $this->replyBold($message, '❌ برای تعیین سطح دسترسی باید روی پیام خود کاربر ریپلای کنی.');
            return;
        }
        $targetId = (int)$reply->senderId;
        $ownerId = (int)($this->getSelf()['id'] ?? 0);
        if ($targetId <= 0 || $targetId === $ownerId) {
            $this->replyBold($message, '❌ سطح دسترسی مالک قابل تغییر نیست.');
            return;
        }
        $level = (int)$m[1];
        $perms = $this->readJson(self::PERM_FILE);
        $perms[(string)$targetId] = $level;
        $this->writeJson(self::PERM_FILE, $perms);
        $this->replyBold($message, "✅ سطح دسترسی کاربر {$targetId} روی سطح {$level} تنظیم شد.");
    }

    /** The full command menu sent by .help / .menu / منو. */
    private function helpText(): string
    {
        $line = '--------------------------------';
        return "<b>SELF BOT — راهنمای دستورات</b>\n{$line}\n\n" .

                "<b>[ قیمت و ارز ]</b>\n" .
                "<code>.arz</code> / <code>.price</code> / <code>قیمت</code> / <code>ارزش</code> — نرخ لحظه‌ای بازار\n" .
                "<code>قیمت تتر</code> / <code>.arz btc</code> — قیمت یک مورد\n" .
                "<code>قیمت 50 تون</code> — تبدیل مقدار\n" .
                "<code>.pricetest</code> — عیب‌یابی منابع قیمت (مالک)\n" .
                "<code>.arz on|off|status</code> — روشن/خاموش کردن سیستم ارز (مالک)\n" .
                "دسترسی: همه\n\n" .

                "<b>[ هوش مصنوعی ]</b>\n" .
                "<code>.gpt سوال</code> — پرسش از ChatGPT\n" .
                "دسترسی: همه\n\n" .

                "<b>[ رسانه ]</b>\n" .
                "<code>.stt</code> — تبدیل ویس به متن (با ریپلای)\n" .
                "<code>.image توضیح</code> — ساخت تصویر\n" .
                "دسترسی: همه\n\n" .

                "<b>[ دانلود ]</b>\n" .
                "<code>.yt لینک</code> — یوتیوب\n" .
                "<code>.ig لینک</code> — اینستاگرام\n" .
                "دسترسی: همه\n\n" .

                "<b>[ بازی حدس کلمه ]</b>\n" .
                "<code>.game</code> — ساخت لابی\n" .
                "<code>.join</code> — ورود به بازی\n" .
                "<code>.startgame</code> — شروع بازی\n" .
                "<code>.endgame</code> — پایان بازی\n" .
                "دسترسی: همه\n\n" .

                "<b>[ معامله و اعتبار ]</b>\n" .
                "<code>.check [کاربر]</code> — بررسی لیست تبر و امتیاز\n" .
                "<code>.profile [کاربر]</code> / <code>پروفایل</code> — پروفایل معامله\n" .
                "<code>.points</code> / <code>points</code> / <code>لیست امتیازات</code> — رتبه‌بندی امتیاز کاربران\n" .
                "<code>.rules</code> / <code>قوانین</code> — قوانین گپ\n" .
                "<code>.vaset</code> / <code>واسطه</code> / <code>واسطه ها</code> — واسطه‌های معتبر\n" .
                "دسترسی: همه\n\n" .

                "<b>[ لیست تبر ]</b>\n" .
                "<code>.scamlist</code> / <code>لیست تبر</code> — نمایش لیست کامل (عمومی)\n" .
                "<code>.scam @username دلیل</code> / <code>ثبت تبر</code> — ثبت مورد جدید\n" .
                "<code>.unscam @username</code> / <code>حذف تبر</code> — حذف از لیست\n" .
                "دسترسی: مشاهده همه؛ ثبت و حذف سطح ۲ به بالا\n\n" .

                "<b>[ مدیریت گروه ]</b>\n" .
                "<code>.ban</code> / <code>بن</code> — <code>.unban</code> / <code>رفع بن</code>\n" .
                "<code>.mute</code> / <code>سکوت</code> — <code>.unmute</code> / <code>رفع سکوت</code>\n" .
                "<code>.warn</code> / <code>اخطار</code> — <code>.unwarn</code> / <code>حذف اخطار</code>\n" .
                "<code>.warns</code> / <code>اخطارها</code> — <code>.clearwarns</code> / <code>پاکسازی اخطارها</code>\n" .
                "🟢 <b>اعتبار مثبت از (0 تا 5):</b> <code>.rep 3 @user توضیح</code> / <code>اعتبار مثبت</code> — سطح ۲ به بالا\n" .
                "🔴 <b>اعتبار منفی از (0 تا 5):</b> <code>.unrep 2 @user دلیل</code> / <code>.negrep</code> / <code>اعتبار منفی</code> — سطح ۲ به بالا\n" .
                "(بدون عدد = 1؛ عدد 0 = صفر کردن؛ با ریپلای: <code>.rep 3</code>)\n" .
                "<code>.setrules</code> / <code>تنظیم قوانین</code>\n" .
                "<code>.setvaset</code> / <code>افزودن واسطه</code> — <code>.delvaset</code> / <code>حذف واسطه</code>\n" .
                "<code>.addbad</code> / <code>افزودن کلمه ممنوع</code> — <code>.delbad</code> / <code>حذف کلمه ممنوع</code>\n" .
                "<code>.antispam on|off</code> / <code>.antiraid on|off</code>\n" .
                "<code>.autodel on|off|30</code> / <code>.digibot</code> — حذف خودکار پیام‌های دیجی‌بات و ربات\n" .
                "<code>.addgroup</code> / <code>.delgroup</code> / <code>.groups</code>\n" .
                "<code>.loga</code> — گزارش اقدامات ادمین\n" .
                "سطح ۱: مدیریت کامل گروه و تنظیمات\n" .
                "سطح ۲: اخطار، اعتبار و مدیریت لیست تبر\n" .
                "سطح ۳: مشاهده سوابق اخطار\n" .
                "سطح ۴: بدون دسترسی مدیریتی؛ فقط دستورات عمومی\n" .
                "تعیین سطح فقط توسط مالک با ریپلای و <code>.setperm 1..4</code> — حذف: <code>.delperm</code> — لیست: <code>.perms</code>\n\n" .

                "<b>[ ابزار ]</b>\n" .
                "<code>.time</code> — ساعت و تاریخ\n" .
                "<code>.id</code> — آیدی کاربر (با ریپلای یا آیدی عددی)\n" .
                "<code>.user آیدی_عددی</code> / <code>.whois</code> — پیدا کردن یوزرنیم با آیدی عددی\n" .
                "<code>.info</code> — اطلاعات چت\n" .
                "<code>.roll 3d20</code> — تاس\n" .
                "<code>.summary</code> / <code>.sentiment</code> — خلاصه و تحلیل احساسات\n" .
                "<code>.save</code> / <code>.get</code> / <code>.del</code> / <code>.notes</code>\n" .
                "<code>.autobio</code> / <code>.autotyping</code> / <code>.pricetest</code>\n" .
                "<code>.imsleep</code> / <code>.imwokeup</code> — حالت خواب و اطلاع‌رسانی سیو مسیج\n" .
                "<code>.bangpt</code> / <code>.unbangpt</code> / <code>.bangptlist</code>\n" .
                "دسترسی: مالک\n\n" .

                "<b>[ خودکار ]</b>\n" .
                "هشدار خودکار لیست تبر\n" .
                "آنتی‌اسپم مرحله‌ای: اخطار، سپس سکوت ۱۰ دقیقه، سپس بن\n" .
                "ضدخیانت ادمین: ۳ بن در ۳۰ ثانیه، سپس حذف ادمین\n" .
                "سکوت ۲۴ ساعته پس از ۳ اخطار\n" .
                "آنتی‌اسپم .gpt: ۳ پیام در ۳۰ ثانیه، سپس بن\n\n" .
                "<b>[ مدیریت سرور (SSH) ]</b>\n" .
                "دیدن وضعیت و لاگ زنده: <code>journalctl -u selfbot -f</code>\n" .
                "ری‌استارت بات: <code>systemctl restart selfbot</code>\n" .
                "توقف بات: <code>systemctl stop selfbot</code>\n" .
                "{$line}\n" .
                "پیشوند دستورها: <code>.</code> — مثال: <code>.arz</code>";
    }

    /**
     * Sends «<b>text</b>». If Telegram rejects the HTML (e.g. an exception message or user
     * input containing '<'), falls back to plain text — a failed notice must never crash a handler.
     */
    private function sendBoldSafe(int $chatId, string $text, ?int $replyToId): void
    {
        $params = ['peer' => $chatId, 'message' => "<b>{$text}</b>", 'parse_mode' => 'HTML'];
        if ($replyToId !== null) {
            $params['reply_to'] = ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $replyToId];
        }
        try {
            $res = $this->messages->sendMessage($params);
            $sentId = $this->extractSentMessageId($res);
            if ($sentId !== null && $chatId < 0 && $this->isAllowedGroup($chatId)) {
                $cfg = $this->getAutoDeleteConfig();
                if (!empty($cfg['enabled'])) {
                    $toDelete = $replyToId !== null ? [$sentId, $replyToId] : [$sentId];
                    $this->scheduleMessageDelete($chatId, $toDelete, (int)$cfg['seconds']);
                }
            }
            return;
        } catch (\Throwable $e) {
            // fall through to plain text
        }
        try {
            unset($params['parse_mode']);
            $params['message'] = mb_substr(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'), 0, 4000, 'UTF-8');
            $this->messages->sendMessage($params);
        } catch (\Throwable $e) {
            $this->logger('sendBold failed: ' . $e->getMessage(), Logger::WARNING);
        }
    }

    private function replyBold(Message $message, string $text): void
    {
        $this->sendBoldSafe($message->chatId, $text, $message->id);
    }

    private function sendBold(int $chatId, string $text, ?int $replyToId = null): void
    {
        $this->sendBoldSafe($chatId, $text, $replyToId);
    }

    private function getBannedUsers(): array { return $this->readJson(self::BAN_FILE); }
    private function saveBannedUsers(array $u): void { $this->writeJson(self::BAN_FILE, $u); }
    private function getSpamTracker(): array { return $this->readJson(self::SPAM_FILE); }
    private function saveSpamTracker(array $d): void { $this->writeJson(self::SPAM_FILE, $d); }
    private function getReplyTracker(): array { return $this->readJson(self::REPLY_FILE); }
    private function saveReplyTracker(array $d): void { $this->writeJson(self::REPLY_FILE, $d); }

    private function getUserName(int $userId): string
    {
        try {
            $info = $this->getInfo($userId);
            if (!empty($info['User']['username'])) {
                return '@' . $info['User']['username'];
            }
            $first = $info['User']['first_name'] ?? '';
            $last  = $info['User']['last_name'] ?? '';
            $full  = trim("{$first} {$last}");
            if ($full !== '') return $full;
            return "User {$userId}";
        } catch (\Throwable $e) {
            return "User {$userId}";
        }
    }

    private function checkSpam(int $userId): bool
    {
        $tracker = $this->getSpamTracker();
        $now = time();

        foreach ($tracker as $id => $timestamps) {
            $tracker[$id] = array_values(array_filter($timestamps, fn($t) => ($now - $t) < self::SPAM_WINDOW));
            if (empty($tracker[$id])) unset($tracker[$id]);
        }

        if (!isset($tracker[$userId])) $tracker[$userId] = [];
        $tracker[$userId][] = $now;
        $this->saveSpamTracker($tracker);

        return count($tracker[$userId]) >= self::SPAM_LIMIT;
    }

    private function deleteRepliesTo(int $userId): void
    {
        $tracker = $this->getReplyTracker();
        if (!isset($tracker[$userId])) return;

        $byChat = [];
        foreach ($tracker[$userId] as $item) {
            // legacy entries (bare ids, chat unknown) are skipped on purpose: deleting by a bare
            // id could hit an unrelated message in another chat
            if (!is_array($item) || !isset($item['c'], $item['i'])) continue;
            $byChat[(int)$item['c']][] = (int)$item['i'];
        }
        foreach ($byChat as $chatId => $ids) {
            foreach (array_chunk($ids, 100) as $chunk) {
                if (!$this->deleteChatMessages((int)$chatId, $chunk)) {
                    $this->logger("Delete replies failed in chat {$chatId}", Logger::WARNING);
                }
            }
        }
        unset($tracker[$userId]);
        $this->saveReplyTracker($tracker);
    }

    // ==========================================================
    // Cron jobs
    // ==========================================================
    #[Cron(40.0)]
    public function animateBio(): void
    {
        if (!$this->autoBioEnabled) return;
        $this->frameIndex = ($this->frameIndex + 1) % count($this->frames);
        $this->updateBio();
    }

    #[Cron(300.0)]
    public function cleanupTrackers(): void
    {
        $now = time();
        foreach ($this->antiSpamTracker as $k => $entries) {
            if (!array_filter($entries, fn($e) => ($now - $e['time']) <= 25)) unset($this->antiSpamTracker[$k]);
        }
        foreach ($this->antiSpamStages as $k => $st) {
            if ($now - ($st['last'] ?? 0) > 3600) unset($this->antiSpamStages[$k]);
        }
        foreach ($this->antiRaidTracker as $k => $ts) {
            if (!array_filter($ts, fn($t) => ($now - $t) <= self::ANTIRAID_WINDOW)) unset($this->antiRaidTracker[$k]);
        }
        foreach ($this->scamAlertCooldown as $k => $t) {
            if ($now - $t > 60) unset($this->scamAlertCooldown[$k]);
        }
        foreach ($this->adminCache as $k => $c) {
            if ($now - $c['time'] > 600) unset($this->adminCache[$k]);
        }
        foreach ($this->priceCache as $k => $c) {
            if ($now - $c['time'] > self::PRICE_STALE_MAX + 60) unset($this->priceCache[$k]);
        }
        foreach ($this->typingActive as $k => $t) {
            if ($t <= $now) unset($this->typingActive[$k]);
        }
    }

    #[Cron(60.0)]
    public function refreshTime(): void
    {
        if (!$this->autoBioEnabled) return;
        $this->updateBio();
    }

    #[Cron(2.0)]
    public function gameCheckTimeouts(): void
    {
        $this->gameTick();
    }

    private function updateBio(): void
    {
        date_default_timezone_set('Asia/Tehran');

        $moon = $this->frames[$this->frameIndex];
        $time = date('H:i');
        $date = date('Y/m/d');

        $newBio = "{$moon} " . self::BASE_BIO . " {$time} {$date}";

        if ($newBio === $this->lastBio) return;

        try {
            $this->account->updateProfile(['about' => $newBio]);
            $this->lastBio = $newBio;
        } catch (FloodWaitError $e) {
            $this->logger("FLOOD_WAIT: " . $e->getWaitTime() . "s - bio paused.");
        } catch (\Throwable $e) {
            $this->logger('Bio error: ' . $e->getMessage());
        }
    }

    // ==========================================================
    // Main Handler
    // ==========================================================
    #[Handler]
    public function handleMessage(Message $message): void
    {
        $selfId = $this->getSelf()['id'];
        $isFromMe = ($message->out || $message->senderId === $selfId);
        $senderId = $message->senderId;
        $inAllowedGroup = ($message->chatId < 0 && $this->isAllowedGroup($message->chatId));

        if (!$isFromMe && $inAllowedGroup && $senderId !== null && $senderId > 0) {
            $autoDelCfg = $this->getAutoDeleteConfig();
            if (!empty($autoDelCfg['enabled']) && $this->isDigiBot($senderId)) {
                $this->scheduleMessageDelete($message->chatId, [$message->id], (int)$autoDelCfg['seconds']);
            }
        }

        $text = trim((string)($message->message ?? ''));
        $text = $this->normalizeCommandText($text);

        if (!$isFromMe) {
            $this->handleSleepIncoming($message, $text, (int)$selfId, $senderId);
        }

        if ($text === '') return;

        if ($inAllowedGroup && $text === 'تاریخ عضویت') {
            $autoDelCfg = $this->getAutoDeleteConfig();
            if (!empty($autoDelCfg['enabled'])) {
                $this->scheduleMessageDelete($message->chatId, [$message->id], (int)$autoDelCfg['seconds']);
            }
        }

        if (str_starts_with($text, '.') || str_starts_with($text, '/') || $text === 'قوانین' || $text === 'واسطه') {
            $this->logger("[CMD] chat={$message->chatId} fromMe=" . ($isFromMe ? '1' : '0') . " text=" . mb_substr($text, 0, 50), Logger::WARNING);
        }

        // ============================================
        // .help / /help / .menu
        // ============================================
        if ($text === '.help' || $text === '/help' || $text === '.menu'
            || $text === 'help' || $text === 'منو' || $text === 'راهنما' || $text === 'دستورات') {
            $helpText = $this->helpText();

            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => $helpText,
                'parse_mode' => 'HTML',
                'reply_to' => [
                    '_' => 'inputReplyToMessage',
                    'reply_to_msg_id' => $message->id,
                ],
            ]);
            return;
        }

        // ============================================
        // Scammer auto-alert & public trade/group commands
        // ============================================
        if (!$isFromMe && $inAllowedGroup) {
            if ($this->checkGroupAntiSpam($message, $text, $senderId)) {
                return;
            }
            // $this->checkIncomingForScammers($message, $text, $senderId);   // method is commented out below — calling it threw "undefined method" and killed every non-owner message
        }

        // Public trade / reputation lookups (.check, profile, scamlist, rules, vaset):
        // only in groups registered with .addgroup — the owner can use them anywhere.
        if ($isFromMe || $inAllowedGroup) {
        if (preg_match('/^\.check(?:\s+(.*))?$/is', $text, $m)) {
            $this->handleScamCommand($message, 'check', trim($m[1] ?? ''));
            return;
        }

        if (preg_match('/^\.profile(?:\s+(.*))?$/is', $text, $m) || preg_match('/^پروفایل(?:\s+(@[a-zA-Z0-9_]{4,}|\d{5,15}))?$/u', $text, $m)) {
            $this->handleRepCommand($message, 'profile', trim($m[1] ?? ''));
            return;
        }

        if (preg_match('/^(?:\.?points|\.?لیست امتیازات)(?:\s+([+\-]|مثبت|منفی|pos|neg))?$/iu', $text, $m)) {
            $this->handlePointsCommand($message, trim($m[1] ?? ''));
            return;
        }

        if ($text === '.scamlist' || $text === 'لیست تبر' || $text === 'لیست تبرها') {
            $this->handleScamCommand($message, 'scamlist', '');
            return;
        }

        if ($text === '.rules' || $text === 'قوانین') {
            $this->handleGroupTextCommand($message, 'rules', '', false);
            return;
        }

        if ($text === '.vaset' || $text === '.escrow' || $text === 'واسطه' || $text === 'واسطه ها' || $text === 'واسطه‌ها') {
            $this->handleVasetCommand($message, 'list', '');
            return;
        }

        if (preg_match('/^\.(user|getuser|whois)(?:\s+(.*))?$/is', $text, $m)) {
            $this->handleLookupUserCommand($message, trim($m[2] ?? ''));
            return;
        }
        }

        // Public command words take precedence over in-game answers.
        if (!str_starts_with($text, '.') && !str_starts_with($text, '/') && $this->gameHandleAnswer($message, $text)) {
            return;
        }

        // Owner toggle for the entire currency/price system
        if ($isFromMe && preg_match('/^[.\/](?:arz|price|arzsystem)\s+(on|off|status)$/i', $text, $m)) {
            $arg = strtolower($m[1]);
            if ($arg === 'on') {
                $this->setPriceSystemEnabled(true);
                $this->replyBold($message, 'سیستم قیمت و ارز فعال شد.');
            } elseif ($arg === 'off') {
                $this->setPriceSystemEnabled(false);
                $this->replyBold($message, 'سیستم قیمت و ارز غیرفعال شد.');
            } else {
                $this->replyBold($message, 'وضعیت سیستم قیمت و ارز: ' . ($this->isPriceSystemEnabled() ? 'فعال' : 'غیرفعال'));
            }
            return;
        }

        // قیمت / ارز / ارزش / .arz / .price  (async: a slow price API must never freeze the bot)
        if ($this->isPriceSystemEnabled()) {
            if (preg_match('/^[.\/](?:arz|price)(?:[\s:،=\-]+(.*))?$/iu', $text, $m)) {
                $priceArgs = trim($m[1] ?? '');
                \Amp\async(function () use ($message, $priceArgs) {
                    $this->handlePriceCommand($message, $priceArgs);
                });
                return;
            }

            if (preg_match('/^(?:ارز|ارزش|قیمت|نرخ)(?:[\s:،=\-]+(.*))?$/iu', $text, $m)) {
                $priceArgs = trim($m[1] ?? '');
                if ($priceArgs === '' || $this->isKnownCurrencyOrAmount($priceArgs)) {
                    \Amp\async(function () use ($message, $priceArgs) {
                        $this->handlePriceCommand($message, $priceArgs);
                    });
                    return;
                }
            }

            if ($this->isQuickPriceQuery($text)) {
                \Amp\async(function () use ($message, $text) {
                    $this->handlePriceCommand($message, $text);
                });
                return;
            }
        }

        // ============================================
        // 🎮 Chain-word game commands
        // ============================================
        if ($text === '.game') {
            $this->gameCreateLobby($message);
            return;
        }

        if ($text === '.join') {
            $this->gameJoinLobby($message, $isFromMe);
            return;
        }

        if ($text === '.startgame') {
            $this->gameStart($message, $isFromMe);
            return;
        }

        if ($text === '.endgame') {
            $this->gameEnd($message, $isFromMe);
            return;
        }


        // ============================================
        // .image
        // ============================================
        if (str_starts_with($text, '.image ')) {
            $prompt = trim(substr($text, 7));

            if ($prompt === '') {
                $this->replyBold($message, 'Usage: .image description');
                return;
            }
            if (!$this->acquireHeavySlot($message, $isFromMe, $senderId)) return;

            \Amp\async(function () use ($message, $prompt) {
                $tempFile = null;
                try {
                    $this->sendBold($message->chatId, 'Generating image...', $message->id);

                    $payload = json_encode([
                        'prompt' => $prompt,
                        'params' => ['width' => 512, 'height' => 512, 'steps' => 20, 'n' => 1],
                        'nsfw' => false,
                        'censor_nsfw' => true,
                        'r2' => true,
                    ], JSON_UNESCAPED_UNICODE);

                    $submitBody = $this->httpPostViaProxy(
                        'https://stablehorde.net/api/v2/generate/async',
                        ['Content-Type: application/json', 'apikey: 0000000000'],
                        $payload
                    );
                    $result = json_decode($submitBody, true);
                    $jobId = $result['id'] ?? null;

                    if ($jobId === null) throw new \RuntimeException('Failed to submit.');

                    for ($i = 0; $i < 60; $i++) {
                        \Amp\delay(3);
                        $checkBody = $this->httpGetViaProxy(
                            "https://stablehorde.net/api/v2/generate/check/{$jobId}",
                            ['apikey: 0000000000']
                        );
                        $status = json_decode($checkBody, true);
                        if (!empty($status['done'])) break;
                        if (!empty($status['faulted'])) throw new \RuntimeException('Generation failed.');
                    }

                    $statusBody = $this->httpGetViaProxy(
                        "https://stablehorde.net/api/v2/generate/status/{$jobId}",
                        ['apikey: 0000000000']
                    );
                    $final = json_decode($statusBody, true);
                    $imageUrl = $final['generations'][0]['img'] ?? null;
                    if ($imageUrl === null || !$this->isPublicHttpUrl((string)$imageUrl)) {
                        throw new \RuntimeException('No valid image URL.');
                    }

                    $tempFile = sys_get_temp_dir() . '/horde_' . uniqid() . '.jpg';
                    $this->downloadViaProxy($imageUrl, $tempFile);

                    $this->messages->sendMedia([
                        'peer' => $message->chatId,
                        'media' => ['_' => 'inputMediaUploadedPhoto', 'file' => $tempFile],
                        'message' => $prompt,
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);
                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'Image error: ' . $e->getMessage(), $message->id);
                } finally {
                    $this->activeHeavyJobs = max(0, $this->activeHeavyJobs - 1);
                    if ($tempFile !== null) @unlink($tempFile);
                }
            });
            return;
        }

        // ============================================
        // .stt
        // ============================================
        if ($text === '.stt') {
            $replied = $message->getReply(Message::class);
            if ($replied === null) {
                $this->replyBold($message, 'Reply to a voice message with .stt');
                return;
            }
            if (($replied->media ?? null) === null) {
                $this->replyBold($message, 'Not an audio file.');
                return;
            }
            if (($replied->media->size ?? 0) > 20 * 1024 * 1024) {
                $this->replyBold($message, 'File too large (max 20MB).');
                return;
            }
            if (!$this->acquireHeavySlot($message, $isFromMe, $senderId)) return;

            \Amp\async(function () use ($message, $replied) {
                $tempFile = null;
                try {
                    $this->sendBold($message->chatId, 'Transcribing...', $message->id);

                    $tempFile = sys_get_temp_dir() . '/voice_' . uniqid() . '.ogg';
                    $replied->media->downloadToFile($tempFile);
                    $fileContent = \Amp\File\read($tempFile);

                    $boundary = '----WebKitFormBoundary' . bin2hex(random_bytes(8));
                    $body = "--{$boundary}\r\n";
                    $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"voice.ogg\"\r\n";
                    $body .= "Content-Type: audio/ogg\r\n\r\n";
                    $body .= $fileContent . "\r\n";
                    $body .= "--{$boundary}\r\n";
                    $body .= "Content-Disposition: form-data; name=\"model\"\r\n\r\n";
                    $body .= "whisper-large-v3\r\n";
                    $body .= "--{$boundary}--\r\n";

                    global $config;
                    $responseBody = $this->httpPostViaProxy(
                        'https://api.groq.com/openai/v1/audio/transcriptions',
                        [
                            'Authorization: Bearer ' . $config['groq_key'],
                            'Content-Type: multipart/form-data; boundary=' . $boundary,
                        ],
                        $body
                    );
                    $result = json_decode($responseBody, true);
                    @unlink($tempFile);

                    if (isset($result['error'])) throw new \RuntimeException($result['error']['message']);

                    $transcript = $result['text'] ?? 'No text.';
                    $this->messages->sendMessage([
                        'peer' => $message->chatId,
                        'message' => "<b>Transcript:</b>\n\n" . htmlspecialchars($transcript, ENT_QUOTES),
                        'parse_mode' => 'HTML',
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);
                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'STT error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES), $message->id);
                } finally {
                    $this->activeHeavyJobs = max(0, $this->activeHeavyJobs - 1);
                    if ($tempFile !== null) @unlink($tempFile);
                }
            });
            return;
        }

        // ============================================
        // .summary (owner only)
        // ============================================
        if ($isFromMe && $text === '.summary') {
            \Amp\async(function () use ($message) {
                try {
                    $this->sendBold($message->chatId, 'Reading messages...', $message->id);

                    $history = $this->messages->getHistory(['peer' => $message->chatId, 'limit' => 50]);
                    $msgs = [];
                    foreach ($history['messages'] ?? [] as $m) {
                        if (!empty($m['message'])) $msgs[] = $m['message'];
                    }

                    if (empty($msgs)) {
                        $this->sendBold($message->chatId, 'No messages found.', $message->id);
                        return;
                    }

                    $joined = implode("\n---\n", array_reverse($msgs));
                    $prompt = "Summarize:\n\n{$joined}";
                    $reply = $this->askChatGPT($prompt);

                    $this->messages->sendMessage([
                        'peer' => $message->chatId,
                        'message' => "<b>Summary:</b>\n\n" . htmlspecialchars($reply, ENT_QUOTES),
                        'parse_mode' => 'HTML',
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);
                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'Summary error: ' . $e->getMessage(), $message->id);
                }
            });
            return;
        }

        // ============================================
        // .sentiment (owner only)
        // ============================================
        if ($isFromMe && $text === '.sentiment') {
            $replied = $message->getReply(Message::class);
            if ($replied === null) {
                $this->replyBold($message, 'Reply to a message with .sentiment');
                return;
            }
            $targetText = trim((string)($replied->message ?? ''));
            if ($targetText === '') {
                $this->replyBold($message, 'Not text.');
                return;
            }

            \Amp\async(function () use ($message, $targetText) {
                try {
                    $this->sendBold($message->chatId, 'Analyzing...', $message->id);
                    $prompt = "Analyze sentiment (positive/negative/neutral):\n\n{$targetText}";
                    $reply = $this->askChatGPT($prompt);

                    $this->messages->sendMessage([
                        'peer' => $message->chatId,
                        'message' => "<b>Sentiment:</b>\n\n" . htmlspecialchars($reply, ENT_QUOTES),
                        'parse_mode' => 'HTML',
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);
                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'Error: ' . $e->getMessage(), $message->id);
                }
            });
            return;
        }

        // ============================================
        // .bangpt / .unbangpt / .bangptlist
        // ============================================
        if ($isFromMe && $text === '.bangpt') {
            $replied = $message->getReply(Message::class);
            if ($replied === null || $replied->senderId === null) {
                $this->replyBold($message, 'Reply to a user with .bangpt');
                return;
            }
            $targetId = $replied->senderId;
            $banned = $this->getBannedUsers();
            if (!in_array($targetId, $banned, true)) {
                $banned[] = $targetId;
                $this->saveBannedUsers($banned);
                $this->deleteRepliesTo($targetId);
                $this->replyBold($message, "User {$targetId} banned. Previous replies deleted.");
            } else {
                $this->replyBold($message, 'Already banned.');
            }
            return;
        }

        if ($isFromMe && $text === '.unbangpt') {
            $replied = $message->getReply(Message::class);
            if ($replied === null || $replied->senderId === null) {
                $this->replyBold($message, 'Reply to a user with .unbangpt');
                return;
            }
            $targetId = $replied->senderId;
            $banned = $this->getBannedUsers();
            $key = array_search($targetId, $banned, true);
            if ($key !== false) {
                unset($banned[$key]);
                $banned = array_values($banned);
                $this->saveBannedUsers($banned);
                $tracker = $this->getSpamTracker();
                unset($tracker[$targetId]);
                $this->saveSpamTracker($tracker);
                $this->replyBold($message, "User {$targetId} unbanned.");
            } else {
                $this->replyBold($message, 'Not banned.');
            }
            return;
        }

        if ($isFromMe && $text === '.bangptlist') {
            $banned = $this->getBannedUsers();
            if (empty($banned)) {
                $this->replyBold($message, 'No banned users.');
                return;
            }
            $list = "<b>Banned:</b>\n";
            foreach ($banned as $id) $list .= "• <code>{$id}</code>\n";
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => $list,
                'parse_mode' => 'HTML',
                'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
            ]);
            return;
        }

        // ============================================
        // .gpt
        // ============================================
        if (str_starts_with($text, '.gpt ')) {
            $banned = $this->getBannedUsers();
            if ($senderId !== null && in_array($senderId, $banned, true)) return;

            if (!$isFromMe && $senderId !== null && $this->checkSpam($senderId)) {
                $banned[] = $senderId;
                $this->saveBannedUsers($banned);
                $this->deleteRepliesTo($senderId);
                $this->replyBold($message, "User {$senderId} banned for spamming.");
                return;
            }

            $prompt = trim(substr($text, 5));
            if ($prompt === '') {
                $this->replyBold($message, 'Usage: .gpt question');
                return;
            }

            \Amp\async(function () use ($message, $prompt, $senderId) {
                try {
                    $reply = $this->askChatGPT($prompt);
                    $sent = $this->messages->sendMessage([
                        'peer' => $message->chatId,
                        'message' => htmlspecialchars($reply, ENT_QUOTES),
                        'parse_mode' => 'HTML',
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);

                    $sentId = $this->extractSentMessageId($sent);
                    if ($sentId !== null && $senderId !== null) {
                        $tracker = $this->getReplyTracker();
                        if (!isset($tracker[$senderId])) $tracker[$senderId] = [];
                        // remember the chat too: ids of supergroup messages are per-chat
                        $tracker[$senderId][] = ['c' => $message->chatId, 'i' => $sentId];
                        $tracker[$senderId] = array_slice($tracker[$senderId], -200);
                        $this->saveReplyTracker($tracker);
                    }
                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'Error: ' . $e->getMessage(), $message->id);
                }
            });
            return;
        }

        // ============================================
        // .yt / .ig
        // ============================================
        if (str_starts_with($text, '.yt ')) {
            $url = trim(substr($text, 4));
            if (!$this->isAllowedMediaUrl($url, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'music.youtube.com'])) {
                $this->replyBold($message, 'Invalid YouTube URL.');
                return;
            }
            if (!$this->acquireHeavySlot($message, $isFromMe, $senderId)) return;

            \Amp\async(function () use ($message, $url) {
                $outputDir = null;
                try {
                    $this->sendBold($message->chatId, 'Downloading from YouTube...', $message->id);
                    $outputDir = sys_get_temp_dir() . '/yt_' . uniqid();
                    if (!is_dir($outputDir)) mkdir($outputDir, 0700, true);

                    $ytDlp = $this->toolPath('yt-dlp');
                    $ffmpeg = $this->toolPath('ffmpeg');
                    $outputTemplate = $outputDir . '/%(title).100s.%(ext)s';

                    $cmd = [
                        $ytDlp, '--no-playlist', '--max-filesize', '50M',
                        '-f', 'bestvideo[height<=720]+bestaudio/best[height<=720]',
                        '--merge-output-format', 'mp4', '-o', $outputTemplate,
                        '--ffmpeg-location', $ffmpeg,
                    ];
                    if ($this->isProxyEnabled()) {
                        global $config;
                        $cmd[] = '--proxy';
                        $cmd[] = 'socks5://' . ($config['proxy_host'] ?? '127.0.0.1') . ':' . ((int)($config['proxy_port'] ?? 10808));
                    }
                    $cmd[] = '--';
                    $cmd[] = $url;
                    $this->runProcess($cmd);

                    $videoFile = null;
                    foreach (glob($outputDir . '/*') as $f) {
                        if (preg_match('/\.(mp4|mkv|webm)$/i', $f)) { $videoFile = $f; break; }
                    }
                    if ($videoFile === null) throw new \RuntimeException('Download failed.');
                    if (filesize($videoFile) > 50 * 1024 * 1024) throw new \RuntimeException('File too large.');

                    $this->messages->sendMedia([
                        'peer' => $message->chatId,
                        'media' => [
                            '_' => 'inputMediaUploadedDocument',
                            'file' => $videoFile,
                            'attributes' => [['_' => 'documentAttributeVideo', 'supports_streaming' => true]],
                        ],
                        'message' => 'From YouTube',
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);

                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'YT error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES), $message->id);
                } finally {
                    $this->activeHeavyJobs = max(0, $this->activeHeavyJobs - 1);
                    $this->removeDir($outputDir ?? '');
                }
            });
            return;
        }

        if (str_starts_with($text, '.ig ')) {
            $url = trim(substr($text, 4));
            if (!$this->isAllowedMediaUrl($url, ['instagram.com', 'www.instagram.com', 'instagr.am'])) {
                $this->replyBold($message, 'Invalid Instagram URL.');
                return;
            }
            if (!$this->acquireHeavySlot($message, $isFromMe, $senderId)) return;

            \Amp\async(function () use ($message, $url) {
                $outputDir = null;
                try {
                    $this->sendBold($message->chatId, 'Downloading from Instagram...', $message->id);
                    $outputDir = sys_get_temp_dir() . '/ig_' . uniqid();
                    if (!is_dir($outputDir)) mkdir($outputDir, 0700, true);

                    $ytDlp = $this->toolPath('yt-dlp');
                    $outputTemplate = $outputDir . '/%(title).100s.%(ext)s';

                    $cmd = [$ytDlp, '--no-playlist', '--max-filesize', '50M', '-o', $outputTemplate];
                    if ($this->isProxyEnabled()) {
                        global $config;
                        $cmd[] = '--proxy';
                        $cmd[] = 'socks5://' . ($config['proxy_host'] ?? '127.0.0.1') . ':' . ((int)($config['proxy_port'] ?? 10808));
                    }
                    $cmd[] = '--';
                    $cmd[] = $url;
                    $this->runProcess($cmd);

                    $mediaFile = null;
                    foreach (glob($outputDir . '/*') as $f) {
                        if (preg_match('/\.(mp4|jpg|jpeg|png|webp)$/i', $f)) { $mediaFile = $f; break; }
                    }
                    if ($mediaFile === null) throw new \RuntimeException('Download failed.');
                    if (filesize($mediaFile) > 50 * 1024 * 1024) throw new \RuntimeException('File too large.');

                    $ext = strtolower(pathinfo($mediaFile, PATHINFO_EXTENSION));
                    $isVideo = in_array($ext, ['mp4', 'webm', 'mkv']);

                    $this->messages->sendMedia([
                        'peer' => $message->chatId,
                        'media' => [
                            '_' => $isVideo ? 'inputMediaUploadedDocument' : 'inputMediaUploadedPhoto',
                            'file' => $mediaFile,
                            ...($isVideo ? ['attributes' => [['_' => 'documentAttributeVideo', 'supports_streaming' => true]]] : []),
                        ],
                        'message' => 'From Instagram',
                        'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
                    ]);

                } catch (\Throwable $e) {
                    $this->sendBold($message->chatId, 'IG error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES), $message->id);
                } finally {
                    $this->activeHeavyJobs = max(0, $this->activeHeavyJobs - 1);
                    $this->removeDir($outputDir ?? '');
                }
            });
            return;
        }
// ============================================
// .del N — حذف N پیام آخر خودت
// ============================================
if ($isFromMe && preg_match('/^\.del\s+(\d+)$/', $text, $m) && !array_key_exists($m[1], $this->readJson(__DIR__ . '/notes.json'))) {
    $count = min((int)$m[1], 100);

    \Amp\async(function () use ($message, $count) {
        try {
            $this->sendBold($message->chatId, "در حال حذف {$count} پیام آخر...", $message->id);

            $selfId = $this->getSelf()['id'];

            // پیام‌های اخیر رو از کش MadelineProto بگیر
            $history = $this->messages->getHistory([
                'peer' => $message->chatId,
                'limit' => 200,
            ]);

            $toDelete = [];

            foreach ($history['messages'] ?? [] as $msg) {
                if (count($toDelete) >= $count) break;
                if (!isset($msg['id'])) continue;

                // چک کن پیام خودته
                $isMine = false;

                if (($msg['out'] ?? false) === true) {
                    $isMine = true;
                }

                $fromId = $msg['sender_id'] ?? $msg['from_id'] ?? null;
                if (is_array($fromId) && ($fromId['_'] ?? '') === 'peerUser' && ($fromId['user_id'] ?? 0) === $selfId) {
                    $isMine = true;
                } elseif (is_int($fromId) && $fromId === $selfId) {
                    $isMine = true;
                }

                if ($isMine) {
                    $toDelete[] = $msg['id'];
                }
            }

            if (empty($toDelete)) {
                $this->sendBold($message->chatId, '❌ پیامی پیدا نشد.', $message->id);
                return;
            }

            // Delete in batches with the right API (channels.* for supergroups/channels,
            // messages.* otherwise). There is deliberately NO cross-fallback: ids of a
            // supergroup passed to messages.deleteMessages would hit unrelated messages.
            $deleted = 0;
            foreach (array_chunk($toDelete, 100) as $chunk) {
                if ($this->deleteChatMessages($message->chatId, $chunk)) {
                    $deleted += count($chunk);
                }
            }

            $confirm = $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => "✅ {$deleted} پیام حذف شد.",
            ]);

            \Amp\delay(3);
            $confirmId = $this->extractSentMessageId($confirm);
            if ($confirmId !== null) {
                $this->deleteChatMessages($message->chatId, [$confirmId]);
            }

        } catch (\Throwable $e) {
            $this->sendBold($message->chatId, 'خطا: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES), $message->id);
        }
    });

    return;
}
        // ============================================
        // Permission-based group administration
        // ============================================
        // The account owner is always level 1. Group admins do not receive
        // bot permissions automatically; only .setperm can grant a level.
        if ($text === '.setperm' || preg_match('/^\.setperm\s+[1-4]$/i', $text)) {
            if (!$isFromMe) {
                $this->replyBold($message, '❌ فقط مالک ربات می‌تواند سطح دسترسی تعیین کند.');
                return;
            }
            $this->handleSetPermCommand($message, $text);
            return;
        }

        if ($text === '.perms' || $text === '.delperm' || preg_match('/^\.delperm\s+\S+$/u', $text)) {
            if (!$isFromMe) {
                $this->replyBold($message, '❌ فقط مالک ربات می‌تواند سطح‌های دسترسی را ببیند یا حذف کند.');
                return;
            }
            if ($text === '.perms') {
                $this->handlePermsListCommand($message);
            } else {
                $this->handleDelPermCommand($message, $text);
            }
            return;
        }

        if ($inAllowedGroup && $senderId !== null) {
            $perm = $this->getUserPermission((int)$senderId);
            $cmdText = trim($text);
            $adminCmd = null;
            $adminArgs = '';

            if (preg_match('/^\.(scam|unscam)(?:\s+(.*))?$/is', $cmdText, $m)) {
                $adminCmd = strtolower($m[1]); $adminArgs = trim($m[2] ?? '');
            } elseif (preg_match('/^\.(warn|unwarn|clearwarns|warns)(?:\s+(.*))?$/is', $cmdText, $m)) {
                $adminCmd = strtolower($m[1]); $adminArgs = trim($m[2] ?? '');
            } elseif (preg_match('/^\.(rep|unrep|negrep)(?:\s+(.*))?$/is', $cmdText, $m)) {
                $adminCmd = strtolower($m[1]); $adminArgs = trim($m[2] ?? '');
            } elseif (preg_match('/^(امتیاز مثبت|امتیاز منفی|اعتبار مثبت|اعتبار منفی)(?:\s+(.*))?$/u', $cmdText, $m)) {
                $rest = trim($m[2] ?? '');
                $isReply = $message->getReply(Message::class) !== null;
                $firstTok = $this->normalizeDigits(preg_split('/\s+/u', $rest, 2)[0] ?? '');
                if ($isReply || preg_match('/^(?:[0-5]|@[a-zA-Z0-9_]{4,}|\d{5,15})$/', $firstTok)) {
                    $adminCmd = str_contains($m[1], 'مثبت') ? 'rep' : 'unrep';
                    $adminArgs = $rest;
                }
            } elseif (preg_match('/^(ثبت تبر|حذف تبر)(?:\s+(.*))?$/u', $cmdText, $m)) {
                $rest = trim($m[2] ?? '');
                if ($rest !== '' || $message->getReply(Message::class) !== null) {
                    $adminCmd = $m[1] === 'ثبت تبر' ? 'scam' : 'unscam';
                    $adminArgs = $rest;
                }
            } elseif (preg_match('/^(بن|رفع بن|سکوت|رفع سکوت|اخطار|حذف اخطار|پاکسازی اخطارها|اخطارها)$/u', $cmdText, $m)) {
                $fa = ['بن'=>'ban', 'رفع بن'=>'unban', 'سکوت'=>'mute', 'رفع سکوت'=>'unmute', 'اخطار'=>'warn', 'حذف اخطار'=>'unwarn', 'پاکسازی اخطارها'=>'clearwarns', 'اخطارها'=>'warns'];
                // Persian aliases only work as exact standalone reply-commands; ordinary sentences are ignored.
                $adminCmd = $fa[$m[1]]; $adminArgs = '';
            } elseif (preg_match('/^\.(ban|unban|mute|unmute)(?:\s+(.*))?$/is', $cmdText, $m)) {
                $adminCmd = strtolower($m[1]); $adminArgs = trim($m[2] ?? '');
            } elseif (preg_match('/^(تنظیم قوانین|افزودن واسطه|حذف واسطه|افزودن کلمه ممنوع|حذف کلمه ممنوع)(?:\s+(.*))?$/u', $cmdText, $m)) {
                $fa = ['تنظیم قوانین'=>'setrules', 'افزودن واسطه'=>'setvaset', 'حذف واسطه'=>'delvaset', 'افزودن کلمه ممنوع'=>'addbad', 'حذف کلمه ممنوع'=>'delbad'];
                $adminCmd = $fa[$m[1]]; $adminArgs = trim($m[2] ?? '');
            } elseif (preg_match('/^\.(setrules|setvaset|delvaset|addbad|delbad|badwords|antispam|antiraid|loga)(?:\s+(.*))?$/is', $cmdText, $m)) {
                $adminCmd = strtolower($m[1]); $adminArgs = trim($m[2] ?? '');
            } elseif (preg_match('/^([+\-])([0-5])$/', $this->normalizeDigits($cmdText), $m) && $message->getReply(Message::class) !== null) {
                $adminCmd = $m[1] === '+' ? 'rep' : 'unrep';
                $adminArgs = $m[2];
            }

            if ($adminCmd !== null) {
                $required = $this->requiredPermissionLevel($adminCmd);
                if ($perm === 0 || $perm > $required) {
                    $this->replyBold($message, '⛔ سطح دسترسی شما برای اجرای این دستور کافی نیست.');
                    return;
                }
                $this->logAdminAction($message, $senderId, $cmdText);

                if (in_array($adminCmd, ['scam', 'unscam'], true)) {
                    $this->handleScamCommand($message, $adminCmd, $adminArgs);
                } elseif (in_array($adminCmd, ['warn', 'unwarn', 'clearwarns', 'warns'], true)) {
                    $this->handleWarnCommand($message, $adminCmd, $adminArgs);
                } elseif (in_array($adminCmd, ['rep', 'unrep', 'negrep'], true)) {
                    $this->handleRepCommand($message, $adminCmd, $adminArgs);
                } elseif (in_array($adminCmd, ['ban', 'unban', 'mute', 'unmute'], true)) {
                    $this->handleGroupModeration($message, $adminCmd, $adminArgs);
                } elseif ($adminCmd === 'setrules') {
                    $this->handleGroupTextCommand($message, 'rules', $adminArgs, true);
                } elseif (in_array($adminCmd, ['setvaset', 'delvaset'], true)) {
                    $this->handleVasetCommand($message, $adminCmd === 'setvaset' ? 'add' : 'del', $adminArgs);
                } elseif (in_array($adminCmd, ['addbad', 'delbad', 'badwords'], true)) {
                    $this->handleBadWordsCommand($message, $adminCmd, $adminArgs);
                } elseif ($adminCmd === 'antispam') {
                    $arg = strtolower($adminArgs ?: 'status');
                    if ($arg === 'on') { $this->antiSpamEnabled = true; $this->replyBold($message, 'آنتی‌اسپم فعال شد.'); }
                    elseif ($arg === 'off') { $this->antiSpamEnabled = false; $this->replyBold($message, 'آنتی‌اسپم غیرفعال شد.'); }
                    else { $this->replyBold($message, 'وضعیت آنتی‌اسپم: ' . ($this->antiSpamEnabled ? 'فعال' : 'غیرفعال')); }
                } elseif ($adminCmd === 'antiraid') {
                    $arg = strtolower($adminArgs ?: 'status');
                    if ($arg === 'on') { $this->antiRaidEnabled = true; $this->replyBold($message, 'ضد حمله فعال شد.'); }
                    elseif ($arg === 'off') { $this->antiRaidEnabled = false; $this->replyBold($message, 'ضد حمله غیرفعال شد.'); }
                    else { $this->replyBold($message, 'وضعیت ضد حمله: ' . ($this->antiRaidEnabled ? 'فعال' : 'غیرفعال')); }
                } elseif ($adminCmd === 'loga') {
                    $this->handleAdminLogCommand($message, $adminArgs);
                }
                return;
            }
        }

        // ============================================
        // Owner-only: typing + simple commands
        // ============================================
        if (!$isFromMe) {
            $this->startTyping($message->chatId);
            return;
        }

        $this->startTyping($message->chatId);

        if ($text === '/ping' || $text === '.ping') {
            $t0 = hrtime(true);
            try {
                $this->updates->getState();
                $ms = (int)round((hrtime(true) - $t0) / 1_000_000);
                $this->replyBold($message, "Pong! | Ping: {$ms} ms | " . date('H:i:s'));
            } catch (\Throwable $e) {
                $ms = (int)round((hrtime(true) - $t0) / 1_000_000);
                $this->replyBold($message, "Pong! | Ping: {$ms} ms (err) | " . date('H:i:s'));
            }
            return;
        }

        if ($text === '.pricetest') {
            $this->handlePriceTest($message);
            return;
        }

        if (preg_match('/^\.(autobio|autotyping)(?:\s+(on|off|status))?$/i', $text, $m)) {
            $which = strtolower($m[1]);
            $arg   = strtolower($m[2] ?? 'status');
            $prop  = $which === 'autobio' ? 'autoBioEnabled' : 'autoTypingEnabled';
            if ($arg === 'on')  $this->$prop = true;
            if ($arg === 'off') $this->$prop = false;
            if ($which === 'autobio' && $arg === 'on') $this->updateBio();
            $this->replyBold($message, ".{$which}: " . ($this->$prop ? 'ON' : 'OFF'));
            return;
        }

        if (preg_match('/^\.loga(?:\s+(.*))?$/is', $text, $m)) {
            $this->handleAdminLogCommand($message, trim($m[1] ?? ''));
            return;
        }

        if (preg_match('/^\.(imsleep|imwokeup)$/i', $text, $m)) {
            $this->handleSleepCommand($message, strtolower($m[1]) === 'imsleep');
            return;
        }

        if (preg_match('/^\.autodel(?:\s+(.*))?$/is', $text, $m)) {
            $this->handleAutoDeleteCommand($message, trim($m[1] ?? ''));
            return;
        }

        if (preg_match('/^\.digibot(?:\s+(.*))?$/is', $text, $m)) {
            $this->handleDigiBotCommand($message, trim($m[1] ?? ''));
            return;
        }

        if (preg_match('/^\.(addgroup|delgroup|groups)(?:\s+(.*))?$/is', $text, $m)) {
            $this->handleAllowedGroupCommand($message, strtolower($m[1]), trim($m[2] ?? ''));
            return;
        }

        if (preg_match('/^\.(ban|unban|mute|unmute)(?:\s+(.*))?$/is', $text, $m)) {
            $mode = strtolower($m[1]);
            $args = trim($m[2] ?? '');
            $this->handleGroupModeration($message, $mode, $args);
            return;
        }

        if (preg_match('/^\.antispam(?:\s+(on|off|status))?$/is', $text, $m)) {
            $arg = strtolower($m[1] ?? 'status');
            if ($arg === 'on') {
                $this->antiSpamEnabled = true;
                $this->replyBold($message, 'آنتی‌اسپم مرحله‌ای فعال شد.');
            } elseif ($arg === 'off') {
                $this->antiSpamEnabled = false;
                $this->replyBold($message, 'آنتی‌اسپم مرحله‌ای غیرفعال شد.');
            } else {
                $state = $this->antiSpamEnabled ? 'فعال' : 'غیرفعال';
                $this->replyBold($message, "وضعیت آنتی‌اسپم: {$state} (حد مجاز: " . self::ANTISPAM_LIMIT . " پیام در " . self::ANTISPAM_WINDOW . " ثانیه)");
            }
            return;
        }

        if (preg_match('/^\.antiraid(?:\s+(on|off|status))?$/is', $text, $m)) {
            $arg = strtolower($m[1] ?? 'status');
            if ($arg === 'on') {
                $this->antiRaidEnabled = true;
                $this->replyBold($message, 'ضد خیانت ادمین‌ها فعال شد.');
            } elseif ($arg === 'off') {
                $this->antiRaidEnabled = false;
                $this->replyBold($message, 'ضد خیانت ادمین‌ها غیرفعال شد.');
            } else {
                $state = $this->antiRaidEnabled ? 'فعال' : 'غیرفعال';
                $this->replyBold($message, "وضعیت ضد خیانت ادمین‌ها: {$state} (حد مجاز: " . self::ANTIRAID_LIMIT . " بن در " . self::ANTIRAID_WINDOW . " ثانیه)");
            }
            return;
        }

        if (preg_match('/^\.id(?:\s+(.*))?$/is', $text, $m)) {
            $idArg = trim($m[1] ?? '');
            if ($idArg !== '') {
                $this->handleLookupUserCommand($message, $idArg);
                return;
            }
            $replied = $message->getReply(Message::class);
            if ($replied === null) { $this->replyBold($message, 'Reply with .id or pass ID: .id 123456789'); return; }
            $this->replyBold($message, "User ID: " . $replied->senderId);
            return;
        }

        if ($text === '.info') {
            $info = $this->getInfo($message->chatId);
            $type = $info['type'] ?? '?';
            $name = $info['Chat']['title'] ?? $info['User']['first_name'] ?? '?';
            $id   = $info['Chat']['id'] ?? $info['User']['id'] ?? '?';
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => "<b>Chat:</b>\nType: {$type}\nName: " . htmlspecialchars($name, ENT_QUOTES) . "\nID: {$id}",
                'parse_mode' => 'HTML',
                'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
            ]);
            return;
        }

        if (preg_match('/^\.roll\s+(\d+)d(\d+)$/', $text, $m)) {
            $count = min((int)$m[1], 20);
            $sides = (int)$m[2];
            if ($sides < 2 || $sides > 1000) { $this->replyBold($message, 'Sides must be 2-1000.'); return; }
            $results = []; $total = 0;
            for ($i = 0; $i < $count; $i++) { $r = random_int(1, $sides); $results[] = $r; $total += $r; }
            $this->replyBold($message, "{$count}d{$sides} -> " . implode(', ', $results) . " (total: {$total})");
            return;
        }

        if ($text === '.time') {
            date_default_timezone_set('Asia/Tehran');
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => "<b>Time:</b> " . date('H:i:s') . "\n<b>Date:</b> " . date('Y/m/d'),
                'parse_mode' => 'HTML',
                'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
            ]);
            return;
        }

        if (preg_match('/^\.save\s+(\S+)$/', $text, $m)) {
            $key = $m[1];
            $keyH = htmlspecialchars($key, ENT_QUOTES);
            $replied = $message->getReply(Message::class);
            if ($replied === null) { $this->replyBold($message, 'Reply with .save key'); return; }
            $noteFile = __DIR__ . '/notes.json';
            $notes = $this->readJson($noteFile);
            $notes[$key] = $replied->message ?? '(empty)';
            $this->writeJson($noteFile, $notes);
            $this->replyBold($message, "Saved: {$keyH}");
            return;
        }

        if (preg_match('/^\.get\s+(\S+)$/', $text, $m)) {
            $key = $m[1];
            $keyH = htmlspecialchars($key, ENT_QUOTES);
            $noteFile = __DIR__ . '/notes.json';
            if (!file_exists($noteFile)) { $this->replyBold($message, 'No notes.'); return; }
            $notes = $this->readJson($noteFile);
            if (!isset($notes[$key])) { $this->replyBold($message, "Not found: {$keyH}"); return; }
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => "<b>{$keyH}:</b>\n" . htmlspecialchars($notes[$key], ENT_QUOTES),
                'parse_mode' => 'HTML',
                'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
            ]);
            return;
        }

        if (preg_match('/^\.del\s+(\S+)$/', $text, $m)) {
            $key = $m[1];
            $keyH = htmlspecialchars($key, ENT_QUOTES);
            $noteFile = __DIR__ . '/notes.json';
            if (!file_exists($noteFile)) { $this->replyBold($message, 'No notes.'); return; }
            $notes = $this->readJson($noteFile);
            if (!isset($notes[$key])) { $this->replyBold($message, "Not found: {$keyH}"); return; }
            unset($notes[$key]);
            $this->writeJson($noteFile, $notes);
            $this->replyBold($message, "Deleted: {$keyH}");
            return;
        }

        if ($text === '.notes') {
            $noteFile = __DIR__ . '/notes.json';
            if (!file_exists($noteFile)) { $this->replyBold($message, 'No notes.'); return; }
            $notes = $this->readJson($noteFile);
            if (empty($notes)) { $this->replyBold($message, 'No notes.'); return; }
            $list = "<b>Notes:</b>\n";
            foreach (array_keys($notes) as $k) $list .= "• <code>" . htmlspecialchars((string)$k, ENT_QUOTES) . "</code>\n";
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => $list,
                'parse_mode' => 'HTML',
                'reply_to' => ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id],
            ]);
            return;
        }
    }

    // ==========================================================
    // 🎮 Chain-word game — self-contained module
    // ==========================================================

    private const GAME_WORDS_PER_PLAYER = 5;     // total words = players × this
    private const GAME_TURN_SECONDS     = 30;
    private const GAME_MAX_MISSES       = 2;     // timeouts before elimination
    private const GAME_MAX_PLAYERS      = 10;
    private const GAME_LOBBY_TTL        = 300;   // idle lobby auto-cancels after 5 min
    private const GAME_POINTS           = 10;
    private const GAME_PENALTY_WRONG    = 2;     // wrong letter / used word / not a real word
    private const GAME_PENALTY_TIMEOUT  = 5;     // turn timed out
    private const GAME_START_WORDS      = ['سلام', 'کتاب', 'دریا', 'باران', 'آسمان', 'زمین', 'دوست', 'مهتاب', 'گلستان', 'پرواز'];
    private const GAME_WORD_REGEX       = '/^[آابپتثجچحخدذرزژسشصضطظعغفقکگلمنوهیءئؤ\x{200C}]+$/u';

    // ---------- small helpers ----------

    private function gameEsc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Clickable (and notifying) mention built only from cached data — never awaits. */
    private function gameMention(array $game, int $uid): string
    {
        $name = $this->gameEsc((string)($game['names'][$uid] ?? "کاربر {$uid}"));
        return "<a href=\"tg://user?id={$uid}\">{$name}</a>";
    }

    /** Fetch a display name (network) and cache it in the game, if it still exists. */
    private function gameFetchName(int $chatId, int $uid): void
    {
        $name = $this->getUserName($uid);
        if (isset($this->games[$chatId])) {
            $this->games[$chatId]['names'][$uid] = $name;
        }
    }

    private function gameClear(int $chatId): void
    {
        unset($this->games[$chatId], $this->gameOwnMsgIds[$chatId]);
    }

    /**
     * Returns the cleaned word, or null when the text is not a single
     * Persian word at all (ordinary chatter, links, sentences, emoji…).
     * Null → the game silently ignores the message.
     */
    private function gameNormalizeWord(string $raw): ?string
    {
        if (mb_strlen($raw, 'UTF-8') > 40) return null;

        $w = preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', trim($raw)) ?? '';
        // harakat, dagger alef, tatweel, bidi marks
        $w = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', $w) ?? '';
        // Arabic → Persian letter forms
        $w = strtr($w, [
            'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه',
            'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'ٱ' => 'ا',
        ]);
        // collapse ZWNJ and drop it from the edges (regex — trim() would corrupt UTF-8 bytes)
        $w = preg_replace('/\x{200C}+/u', "\u{200C}", $w) ?? '';
        $w = preg_replace('/^\x{200C}|\x{200C}$/u', '', $w) ?? '';

        if ($w === '' || preg_match(self::GAME_WORD_REGEX, $w) !== 1) return null;
        return $w;
    }

    private function gameLetters(string $word): array
    {
        return mb_str_split(str_replace("\u{200C}", '', $word), 1, 'UTF-8');
    }

    /** آ and ا are treated as the same letter for chaining. */
    private function gameLetterKey(string $letter): string
    {
        return $letter === 'آ' ? 'ا' : $letter;
    }

    private function gameFirstLetter(string $word): string
    {
        return $this->gameLetterKey($this->gameLetters($word)[0]);
    }

    private function gameLastLetter(string $word): string
    {
        $chars = $this->gameLetters($word);
        for ($i = count($chars) - 1; $i >= 0; $i--) {
            if ($chars[$i] !== 'ء') return $this->gameLetterKey($chars[$i]);
        }
        return $this->gameLetterKey(end($chars));
    }

    private function gameWordKey(string $word): string
    {
        return str_replace("\u{200C}", '', $word);
    }

    private function extractSentMessageId(mixed $sent): ?int
    {
        if (!is_array($sent)) return null;
        if (isset($sent['id']) && is_int($sent['id'])) return $sent['id'];
        foreach (($sent['updates'] ?? []) as $u) {
            if (!is_array($u)) continue;
            if (($u['_'] ?? '') === 'updateMessageID' && isset($u['id'])) return (int)$u['id'];
            if (isset($u['message']['id'])) return (int)$u['message']['id'];
        }
        return null;
    }

    /**
     * Every outgoing message of the game goes through here. Never throws
     * (a failed send must not break the game state or the cron loop).
     */
    private function gameSend(int $chatId, string $text, ?int $replyToId = null): void
    {
        $params = ['peer' => $chatId, 'message' => $text, 'parse_mode' => 'HTML'];
        if ($replyToId !== null) {
            $params['reply_to'] = ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $replyToId];
        }

        try {
            try {
                $sent = $this->messages->sendMessage($params);
            } catch (\Throwable $e) {
                if ($replyToId === null) throw $e;
                // replied-to message may have been deleted — retry without the reply
                unset($params['reply_to']);
                $sent = $this->messages->sendMessage($params);
            }
        } catch (\Throwable $e) {
            $this->logger('Game send error: ' . $e->getMessage(), Logger::WARNING);
            return;
        }

        $sentId = $this->extractSentMessageId($sent);
        if ($sentId !== null) {
            $this->gameOwnMsgIds[$chatId][$sentId] = true;
            // NOTE: array_shift() would renumber the integer keys (= message ids) — use unset().
            while (count($this->gameOwnMsgIds[$chatId]) > 30) {
                unset($this->gameOwnMsgIds[$chatId][array_key_first($this->gameOwnMsgIds[$chatId])]);
            }
        }
    }

    /** Subtracts points (score may go negative) and returns the new score. Synchronous. */
    private function gamePenalize(int $chatId, int $uid, int $points): int
    {
        if (!isset($this->games[$chatId])) return 0;
        $new = ($this->games[$chatId]['scores'][$uid] ?? 0) - $points;
        $this->games[$chatId]['scores'][$uid] = $new;
        return $new;
    }

    private function gamePlayersList(array $game): string
    {
        $out = '';
        foreach ($game['players'] as $i => $pid) {
            $out .= ($i + 1) . '. <b>' . $this->gameMention($game, $pid) . "</b>\n";
        }
        return $out;
    }

    private function gameTurnText(array $game): string
    {
        $pid = $game['players'][$game['currentIndex']];
        return "🔔 نوبت: <b>" . $this->gameMention($game, $pid) . "</b>\n" .
               "حرف موردنیاز: <b>" . $this->gameEsc($game['lastLetter']) . "</b>\n" .
               "⏱ " . self::GAME_TURN_SECONDS . " ثانیه وقت داری!";
    }

    private function gameFormatLeaderboard(array $game, ?int $winnerId = null): string
    {
        $scores = $game['scores'];
        uasort($scores, fn($a, $b) => $b <=> $a);

        $medals = ['🥇', '🥈', '🥉'];
        $out  = "<b>جدول امتیازات:</b>\n";
        $rank = 0;
        foreach ($scores as $uid => $score) {
            $prefix = $medals[$rank] ?? (($rank + 1) . '.');
            $out .= "{$prefix} <b>" . $this->gameMention($game, (int)$uid) . "</b> — {$score} امتیاز\n";
            $rank++;
        }

        if ($winnerId !== null) {
            $out .= "\n🏆 برنده: <b>" . $this->gameMention($game, $winnerId) . "</b>";
        } elseif ($scores !== []) {
            $top     = max($scores);
            $winners = array_keys(array_filter($scores, fn($s) => $s === $top));
            if ($top <= 0) {
                $out .= "\nکسی امتیازی نگرفت 🤷";
            } elseif (count($winners) === 1) {
                $out .= "\n🏆 برنده: <b>" . $this->gameMention($game, (int)$winners[0]) . "</b>";
            } else {
                $names = array_map(fn($u) => $this->gameMention($game, (int)$u), $winners);
                $out .= "\n🤝 مساوی بین: <b>" . implode('، ', $names) . "</b>";
            }
        }
        return $out;
    }

    /** Ends the game: state is removed BEFORE the (awaiting) send so nothing can race it. */
    private function gameFinish(int $chatId, array $game, string $header, ?int $winnerId = null): void
    {
        $this->gameClear($chatId);
        $this->gameSend($chatId, $header . "\n\n" . $this->gameFormatLeaderboard($game, $winnerId));
    }

    // ---------- commands ----------

    private function gameCreateLobby(Message $message): void
    {
        $chatId    = $message->chatId;
        $starterId = $message->senderId;

        if ($chatId >= 0) {
            $this->replyBold($message, '❌ بازی فقط توی گروه کار می‌کنه.');
            return;
        }
        if ($starterId === null || $starterId <= 0) {
            $this->replyBold($message, '❌ نمی‌تونم تو رو شناسایی کنم (ادمین ناشناس؟). با اکانت عادی امتحان کن.');
            return;
        }

        if (isset($this->games[$chatId])) {
            $status = $this->games[$chatId]['state'] === 'active' ? 'در حال اجرا' : 'در حال لابی';
            $this->replyBold($message, "❌ یه بازی توی این گروه هست ({$status}). اول با .endgame تمومش کن.");
            return;
        }

        // check + assign happen with no await in between → two simultaneous .game can't both pass
        $this->games[$chatId] = [
            'state'        => 'lobby',
            'starterId'    => $starterId,
            'players'      => [$starterId],
            'scores'       => [$starterId => 0],
            'misses'       => [$starterId => 0],
            'names'        => [],
            'usedWords'    => [],
            'wordCount'    => 0,
            'maxWords'     => 0,
            'lastLetter'   => '',
            'currentIndex' => 0,
            'turnId'       => 0,
            'turnDeadline' => 0,
            'createdAt'    => time(),
        ];

        $this->gameFetchName($chatId, $starterId);
        $game = $this->games[$chatId] ?? null;
        if ($game === null) return; // cancelled while we were fetching the name

        $this->gameSend($chatId, "🎮 <b>لابی بازی زنجیره کلمات ساخته شد!</b>\n\n" .
            "👥 <b>بازیکنا:</b>\n" . $this->gamePlayersList($game) . "\n" .
            "<b>دستورات:</b>\n" .
            "• ورود خودت: <code>.join</code>\n" .
            "• اضافه کردن نفر دیگه (فقط سازنده): روی پیامش Reply کن و <code>.join</code> بزن\n" .
            "• شروع: <code>.startgame</code>\n" .
            "• لغو: <code>.endgame</code>\n\n" .
            "⏳ لابی بعد از " . (self::GAME_LOBBY_TTL / 60) . " دقیقه بی‌حرکتی خودکار بسته می‌شه.");
    }

    private function gameJoinLobby(Message $message, bool $isFromMe): void
    {
        $chatId   = $message->chatId;
        $senderId = $message->senderId;

        if (!isset($this->games[$chatId])) {
            $this->replyBold($message, '❌ هیچ لابی‌ای نیست. اول با .game بساز.');
            return;
        }
        if ($senderId === null || $senderId <= 0) return;

        // No reply → the sender joins himself. Reply → add the replied user (starter only).
        $targetId = $senderId;
        try {
            $replied = $message->getReply(Message::class);
        } catch (\Throwable $e) {
            $replied = null;
        }
        if ($replied !== null && $replied->senderId !== null) {
            $targetId = $replied->senderId;
        }

        // The above awaited — re-read state, it may have changed meanwhile.
        $game = $this->games[$chatId] ?? null;
        if ($game === null) {
            $this->replyBold($message, '❌ لابی دیگه وجود نداره.');
            return;
        }
        if ($game['state'] !== 'lobby') {
            $this->replyBold($message, '❌ بازی شروع شده. دیگه کسی نمی‌تونه وارد بشه.');
            return;
        }
        if ($targetId <= 0) {
            $this->replyBold($message, '❌ این پیام مال یه کاربر عادی نیست (کانال/ادمین ناشناس).');
            return;
        }
        if ($targetId !== $senderId && $senderId !== $game['starterId'] && !$isFromMe) {
            $this->replyBold($message, '❌ فقط سازنده می‌تونه نفر دیگه اضافه کنه. برای ورود خودت بدون Reply بزن .join');
            return;
        }
        if (in_array($targetId, $game['players'], true)) {
            $this->replyBold($message, '❌ ' . $this->gameEsc($game['names'][$targetId] ?? "کاربر {$targetId}") . ' از قبل توی لابیه.');
            return;
        }
        if (count($game['players']) >= self::GAME_MAX_PLAYERS) {
            $this->replyBold($message, '❌ لابی پره (حداکثر ' . self::GAME_MAX_PLAYERS . ' نفر).');
            return;
        }

        // mutate in one synchronous block
        $this->games[$chatId]['players'][]         = $targetId;
        $this->games[$chatId]['scores'][$targetId] = 0;
        $this->games[$chatId]['misses'][$targetId] = 0;
        $this->games[$chatId]['createdAt']         = time(); // lobby is alive → refresh TTL

        $this->gameFetchName($chatId, $targetId);
        $game = $this->games[$chatId] ?? null;
        if ($game === null) return;

        $this->gameSend($chatId, "✅ <b>" . $this->gameMention($game, $targetId) . "</b> به لابی اضافه شد.\n\n" .
            "👥 <b>بازیکنا:</b>\n" . $this->gamePlayersList($game) . "\n" .
            "برای شروع: <code>.startgame</code>");
    }

    private function gameStart(Message $message, bool $isFromMe): void
    {
        $chatId = $message->chatId;
        $game   = $this->games[$chatId] ?? null;

        if ($game === null) {
            $this->replyBold($message, '❌ هیچ لابی‌ای نیست. اول با .game بساز.');
            return;
        }
        if ($game['state'] !== 'lobby') {
            $this->replyBold($message, '❌ بازی از قبل شروع شده.');
            return;
        }
        if ($message->senderId !== $game['starterId'] && !$isFromMe) {
            $this->replyBold($message, '❌ فقط سازنده‌ی بازی می‌تونه بازی رو شروع کنه.');
            return;
        }
        if (count($game['players']) < 2) {
            $this->replyBold($message, '❌ حداقل ۲ بازیکن لازمه. بقیه با .join وارد بشن.');
            return;
        }

        $startWord = self::GAME_START_WORDS[array_rand(self::GAME_START_WORDS)];

        $game['state']        = 'active';
        $game['lastLetter']   = $this->gameLastLetter($startWord);
        $game['usedWords']    = [$this->gameWordKey($startWord) => true];
        $game['wordCount']    = 0;
        $game['maxWords']     = count($game['players']) * self::GAME_WORDS_PER_PLAYER;
        $game['currentIndex'] = 0;
        $game['turnId']       = 1;
        $game['turnDeadline'] = time() + self::GAME_TURN_SECONDS;
        $this->games[$chatId] = $game;   // single synchronous write, send comes after

        $this->gameSend($chatId, "🎮 <b>بازی شروع شد!</b>\n\n" .
            "👥 <b>بازیکنا:</b>\n" . $this->gamePlayersList($game) . "\n" .
            "کلمه‌ی شروع: <b>" . $this->gameEsc($startWord) . "</b>\n" .
            "تعداد کلمات: <b>{$game['maxWords']}</b>\n" .
            "امتیاز: <b>+" . self::GAME_POINTS . "</b> کلمه‌ی درست | <b>-" . self::GAME_PENALTY_WRONG . "</b> جواب غلط | <b>-" . self::GAME_PENALTY_TIMEOUT . "</b> تایم‌اوت\n" .
            "قانون: " . self::GAME_MAX_MISSES . " بار تایم‌اوت = حذف\n\n" .
            $this->gameTurnText($game));
    }

    private function gameEnd(Message $message, bool $isFromMe): void
    {
        $chatId = $message->chatId;
        $game   = $this->games[$chatId] ?? null;

        if ($game === null) {
            $this->replyBold($message, '❌ هیچ بازی‌ای توی این گروه در جریان نیست.');
            return;
        }

        $senderId = $message->senderId;
        $allowed  = $isFromMe || $senderId === $game['starterId'];
        if (!$allowed && $senderId !== null && $senderId > 0) {
            try { $allowed = $this->isGroupAdmin($chatId, $senderId); } catch (\Throwable $e) { $allowed = false; }
        }
        if (!$allowed) {
            $this->replyBold($message, '❌ فقط سازنده‌ی بازی یا ادمین‌ها می‌تونن بازی رو تموم کنن.');
            return;
        }

        // re-read after the possible await above
        $game = $this->games[$chatId] ?? null;
        if ($game === null) return;

        if ($game['state'] === 'active') {
            $this->gameFinish($chatId, $game, '🏁 <b>بازی توسط ' . ($isFromMe ? 'مالک' : 'سازنده/ادمین') . ' تموم شد!</b>');
        } else {
            $this->gameClear($chatId);
            $this->replyBold($message, '🏁 لابی بازی لغو شد.');
        }
    }

    /**
     * Returns true when the message was consumed as a game move
     * (so the caller must not process it as anything else).
     */
    private function gameHandleAnswer(Message $message, string $text): bool
    {
        $chatId = $message->chatId;
        $game   = $this->games[$chatId] ?? null;

        if ($game === null || $game['state'] !== 'active') return false;

        $playerId = $message->senderId;
        if ($playerId === null) return false;

        // never treat the game's own messages as answers
        if (!empty($this->gameOwnMsgIds[$chatId][$message->id])) return false;

        // not this player's turn / turn already expired (cron will handle the timeout)
        if ($playerId !== ($game['players'][$game['currentIndex']] ?? null)) return false;
        if (time() >= $game['turnDeadline']) return false;

        // not a single Persian word → normal chatter, ignore silently
        $word = $this->gameNormalizeWord($text);
        if ($word === null) return false;

        // an AI check for this turn is already running → swallow extra messages
        if (!empty($game['validating'])) return true;

        $mention = $this->gameMention($game, $playerId);

        if (count($this->gameLetters($word)) < 2) {
            $this->gameSend($chatId, "❌ «" . $this->gameEsc($word) . "» خیلی کوتاهه، دوباره امتحان کن ({$mention}).", $message->id);
            return true;
        }

        if ($this->gameFirstLetter($word) !== $game['lastLetter']) {
            $score = $this->gamePenalize($chatId, $playerId, self::GAME_PENALTY_WRONG);
            $this->gameSend($chatId, "❌ «" . $this->gameEsc($word) . "» باید با «" . $this->gameEsc($game['lastLetter']) . "» شروع بشه.\n" .
                "{$mention}: <b>-" . self::GAME_PENALTY_WRONG . "</b> امتیاز (الان: {$score}) — دوباره امتحان کن.", $message->id);
            return true;
        }

        $key = $this->gameWordKey($word);
        if (isset($game['usedWords'][$key])) {
            $score = $this->gamePenalize($chatId, $playerId, self::GAME_PENALTY_WRONG);
            $this->gameSend($chatId, "❌ «" . $this->gameEsc($word) . "» قبلاً استفاده شده.\n" .
                "{$mention}: <b>-" . self::GAME_PENALTY_WRONG . "</b> امتیاز (الان: {$score}) — دوباره امتحان کن.", $message->id);
            return true;
        }

        // 📖 Is it a real word? (the only await in the answer path — so we lock the
        // turn first and re-validate the whole state afterwards)
        $turnBefore = $game['turnId'];
        $this->games[$chatId]['validating'] = true;
        try {
            $isReal = $this->gameIsRealWord($word);
        } finally {
            if (isset($this->games[$chatId])) unset($this->games[$chatId]['validating']);
        }

        $game = $this->games[$chatId] ?? null;
        if ($game === null || $game['state'] !== 'active' || $game['turnId'] !== $turnBefore) {
            return true; // game ended or the turn timed out while we were checking
        }
        if (!$isReal) {
            $score = $this->gamePenalize($chatId, $playerId, self::GAME_PENALTY_WRONG);
            $this->gameSend($chatId, "❌ «" . $this->gameEsc($word) . "» کلمه‌ی معتبر فارسی نیست.\n" .
                "{$mention}: <b>-" . self::GAME_PENALTY_WRONG . "</b> امتیاز (الان: {$score}) — دوباره امتحان کن.", $message->id);
            return true;
        }

        // ✅ Accepted — the whole state transition below is synchronous (no await),
        // so a second message / the cron can't interleave and double-advance the turn.
        $game['scores'][$playerId] = ($game['scores'][$playerId] ?? 0) + self::GAME_POINTS;
        $game['misses'][$playerId] = 0;
        $game['usedWords'][$key]   = true;
        $game['wordCount']++;
        $game['lastLetter']        = $this->gameLastLetter($word);

        $accepted = "✅ <b>" . $this->gameEsc($word) . "</b> قبول شد!\n" .
                    "امتیاز {$mention}: <b>{$game['scores'][$playerId]}</b>\n" .
                    "کلمه: {$game['wordCount']}/{$game['maxWords']}";

        if ($game['wordCount'] >= $game['maxWords']) {
            $this->gameFinish($chatId, $game, $accepted . "\n\n🏁 <b>بازی تموم شد!</b>");
            return true;
        }

        $game['currentIndex'] = ($game['currentIndex'] + 1) % count($game['players']);
        $game['turnId']++;
        $game['turnDeadline'] = time() + self::GAME_TURN_SECONDS;
        $this->games[$chatId] = $game;

        $this->gameSend($chatId, $accepted . "\n\n" . $this->gameTurnText($game));
        return true;
    }

    /**
     * Asks the LLM whether $word is a genuine Persian word. Results are cached.
     * Fails OPEN: if the API errors or answers oddly, the word is accepted
     * (a broken API must never freeze the game).
     */
    private function gameIsRealWord(string $word): bool
    {
        $key = $this->gameWordKey($word);
        if (isset($this->gameWordCache[$key])) return $this->gameWordCache[$key];

        try {
            $answer = $this->askChatGPT(
                "Is \"{$word}\" a real, valid Persian (Farsi) word that appears in a dictionary " .
                "(noun, verb, adjective, etc.; common place and person names are fine)? " .
                "Gibberish, random letters, or sentences are NOT valid. " .
                "Reply with exactly one word: YES or NO."
            );
        } catch (\Throwable $e) {
            $this->logger('Game word check failed: ' . $e->getMessage(), Logger::WARNING);
            return true;
        }

        $a = mb_strtoupper(trim($answer), 'UTF-8');
        if (str_starts_with($a, 'NO') || str_starts_with($a, 'خیر')) {
            $valid = false;
        } elseif (str_starts_with($a, 'YES') || str_starts_with($a, 'بله')) {
            $valid = true;
        } else {
            return true; // unclear answer → fail open, don't cache
        }

        if (count($this->gameWordCache) > 3000) $this->gameWordCache = [];
        return $this->gameWordCache[$key] = $valid;
    }

    /** Called by the cron when a turn's deadline passed. */
    private function gameHandleTimeout(int $chatId, int $expectedTurnId): void
    {
        $game = $this->games[$chatId] ?? null;
        if ($game === null || $game['state'] !== 'active') return;
        if ($game['turnId'] !== $expectedTurnId) return;      // turn already moved on
        if (time() < $game['turnDeadline']) return;

        $idx = $game['currentIndex'];
        $pid = $game['players'][$idx];
        $game['misses'][$pid] = ($game['misses'][$pid] ?? 0) + 1;
        $game['scores'][$pid] = ($game['scores'][$pid] ?? 0) - self::GAME_PENALTY_TIMEOUT;
        $mention = $this->gameMention($game, $pid);

        $note = "⏰ وقت {$mention} تموم شد! (اخطار {$game['misses'][$pid]}/" . self::GAME_MAX_MISSES .
                "، <b>-" . self::GAME_PENALTY_TIMEOUT . "</b> امتیاز → {$game['scores'][$pid]})";

        if ($game['misses'][$pid] >= self::GAME_MAX_MISSES) {
            array_splice($game['players'], $idx, 1);          // next player slides into $idx
            $note .= "\n⛔ <b>{$mention}</b> از بازی حذف شد.";

            if (count($game['players']) <= 1) {
                $winnerId = $game['players'][0] ?? null;
                $this->gameFinish($chatId, $game, $note . "\n\n🏁 <b>بازی تموم شد!</b>", $winnerId);
                return;
            }
            $game['currentIndex'] = $idx % count($game['players']);
        } else {
            $game['currentIndex'] = ($idx + 1) % count($game['players']);
        }

        $game['turnId']++;
        $game['turnDeadline'] = time() + self::GAME_TURN_SECONDS;
        $this->games[$chatId] = $game;

        $this->gameSend($chatId, $note . "\n\n" . $this->gameTurnText($game));
    }

    private function gameTick(): void
    {
        $now = time();
        foreach (array_keys($this->games) as $chatId) {
            $game = $this->games[$chatId] ?? null;
            if ($game === null) continue;

            try {
                if ($game['state'] === 'lobby') {
                    if ($now - $game['createdAt'] >= self::GAME_LOBBY_TTL) {
                        $this->gameClear((int)$chatId);
                        $this->gameSend((int)$chatId, '⌛ <b>لابی بازی به خاطر بی‌حرکتی بسته شد.</b>');
                    }
                    continue;
                }
                if ($game['state'] === 'active' && $now >= $game['turnDeadline']) {
                    $this->gameHandleTimeout((int)$chatId, $game['turnId']);
                }
            } catch (\Throwable $e) {
                $this->logger('Game tick error: ' . $e->getMessage(), Logger::WARNING);
            }
        }
    }

    // ==========================================================
    // ChatGPT
    // ==========================================================
    private function askChatGPT(string $prompt): string
    {
        global $config;
        $body = json_encode([
            'model' => 'openai/gpt-oss-120b',
            'messages' => [
                ['role' => 'system', 'content' => 'You are a helpful assistant. Keep replies short.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'max_tokens' => 800,
            'reasoning_effort' => 'low', // gpt-oss: reasoning tokens eat max_tokens; keep them small
        ], JSON_UNESCAPED_UNICODE);

        $responseBody = $this->httpPostViaProxy(
            'https://api.groq.com/openai/v1/chat/completions',
            [
                'Authorization: Bearer ' . $config['groq_key'],
                'Content-Type: application/json',
            ],
            $body
        );

        $result = json_decode($responseBody, true);
        if (isset($result['error'])) throw new \RuntimeException($result['error']['message']);
        $content = $result['choices'][0]['message']['content'] ?? '';
        if (!is_string($content) || trim($content) === '') {
            throw new \RuntimeException('Empty response from the model.');
        }
        return $content;
    }

    // ==========================================================
    // Group Moderation (.ban / .unban / .mute / .unmute)
    // ==========================================================
    private function parseDuration(string $token): ?int
    {
        if (!preg_match('/^(\d+)(s|m|h|d)$/i', $token, $m)) {
            return null;
        }
        $value = (int)$m[1];
        if ($value <= 0) return null;

        $multipliers = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];
        $seconds = $value * $multipliers[strtolower($m[2])];
        // Telegram treats < 30s or >= 366d as permanent; clamp minimum to 30s if timed.
        return time() + max(30, $seconds);
    }

    private function handleGroupModeration(Message $message, string $mode, string $args): void
    {
        $target = null;
        $untilDate = 0;
        $durationLabel = 'دائمی';

        $replied = $message->getReply(Message::class);
        $tokens = $args !== '' ? preg_split('/\s+/', $args) : [];

        if ($replied !== null && $replied->senderId !== null) {
            $target = $replied->senderId;
            if (!empty($tokens[0])) {
                $parsed = $this->parseDuration($tokens[0]);
                if ($parsed !== null) {
                    $untilDate = $parsed;
                    $durationLabel = $tokens[0];
                }
            }
        } elseif (!empty($tokens[0])) {
            $first = $tokens[0];
            $target = ctype_digit($first) ? (int)$first : $first;
            if (!empty($tokens[1])) {
                $parsed = $this->parseDuration($tokens[1]);
                if ($parsed !== null) {
                    $untilDate = $parsed;
                    $durationLabel = $tokens[1];
                }
            }
        }

        if ($target === null) {
            $example = $mode === 'mute' ? ".{$mode} @username 10m (یا با ریپلای: .{$mode} 10m)" : ".{$mode} @username (یا با ریپلای: .{$mode})";
            $this->sendHtmlReply($message, "<b>دستور ناقص است. روش صحیح:</b>\n<code>{$example}</code>");
            return;
        }

        $selfId = $this->getSelf()['id'] ?? null;
        if ($selfId !== null && (string)$target === (string)$selfId) {
            $this->replyBold($message, '❌ نمی‌توانید این دستور را روی خودتان اجرا کنید.');
            return;
        }

        $muteKeys = [
            'send_messages', 'send_media', 'send_stickers', 'send_gifs',
            'send_games', 'send_inline', 'embed_links', 'send_polls',
            'send_photos', 'send_videos', 'send_roundvideos', 'send_audios',
            'send_voices', 'send_docs', 'send_plain',
        ];

        $rights = [
            '_' => 'chatBannedRights',
            'until_date' => in_array($mode, ['ban', 'mute'], true) ? $untilDate : 0,
        ];

        if ($mode === 'ban') {
            $rights['view_messages'] = true;
        } elseif ($mode === 'mute') {
            foreach ($muteKeys as $key) {
                $rights[$key] = true;
            }
        } else {
            $rights['view_messages'] = false;
            foreach ($muteKeys as $key) {
                $rights[$key] = false;
            }
        }

        try {
            $this->channels->editBanned(
                channel: $message->chatId,
                participant: $target,
                banned_rights: $rights,
            );
        } catch (\Throwable $e) {
            $this->replyBold($message, '❌ خطا: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
            return;
        }

        $targetLabel = htmlspecialchars((string)$target, ENT_QUOTES);
        $messages = [
            'ban'    => "🚫 کاربر {$targetLabel} از گروه بن شد" . ($untilDate > 0 ? " ({$durationLabel})." : '.'),
            'unban'  => "✅ کاربر {$targetLabel} آنبن شد.",
            'mute'   => "🔇 کاربر {$targetLabel} میوت شد ({$durationLabel}).",
            'unmute' => "🔊 کاربر {$targetLabel} آنمیوت شد.",
        ];
        $this->replyBold($message, $messages[$mode]);
    }

    // ==========================================================
    // Shared Target & Identifier Helpers
    // ==========================================================
    private function normalizeIdentifier(string $value): string
    {
        $clean = trim($value);
        if (str_starts_with($clean, '@')) {
            $clean = substr($clean, 1);
        }
        return strtolower($clean);
    }

    private function resolveTargetAndText(Message $message, string $args): array
    {
        $replied = $message->getReply(Message::class);
        if ($replied !== null && $replied->senderId !== null) {
            return [$replied->senderId, trim($args)];
        }

        $args = trim($args);
        if ($args === '') {
            return [null, ''];
        }

        $parts = preg_split('/\s+/', $args, 2);
        $first = $parts[0];
        $rest  = trim($parts[1] ?? '');
        $target = ctype_digit($first) ? (int)$first : $first;
        return [$target, $rest];
    }

    private function sendHtmlReply(Message $message, string $html, bool $allowAutoDelete = true): ?int
    {
        // Telegram caps a message at 4096 chars — split long output on line breaks
        $chunks = [];
        if (mb_strlen($html, 'UTF-8') <= 3900) {
            $chunks[] = $html;
        } else {
            $cur = '';
            foreach (explode("\n", $html) as $line) {
                if ($cur !== '' && mb_strlen($cur . "\n" . $line, 'UTF-8') > 3900) {
                    $chunks[] = $cur;
                    $cur = '';
                }
                $cur .= ($cur === '' ? '' : "\n") . $line;
            }
            if ($cur !== '') $chunks[] = $cur;
        }

        $firstId = null;
        $sentIds = [];
        foreach ($chunks as $i => $chunk) {
            $params = [
                'peer' => $message->chatId,
                'message' => $chunk,
                'parse_mode' => 'HTML',
            ];
            if ($i === 0) {
                $params['reply_to'] = ['_' => 'inputReplyToMessage', 'reply_to_msg_id' => $message->id];
            }
            $res = $this->messages->sendMessage($params);
            $sid = $this->extractSentMessageId($res);
            if ($sid !== null) {
                $sentIds[] = $sid;
                if ($i === 0) $firstId = $sid;
            }
        }
        if ($allowAutoDelete && !empty($sentIds) && $message->chatId < 0 && $this->isAllowedGroup($message->chatId)) {
            $cfg = $this->getAutoDeleteConfig();
            if (!empty($cfg['enabled'])) {
                $sentIds[] = $message->id;
                $this->scheduleMessageDelete($message->chatId, $sentIds, (int)$cfg['seconds']);
            }
        }
        return $firstId;
    }

    private function sendAutoDeleteHtmlReply(Message $message, string $html, int $seconds = 20): void
    {
        $sentMsg = $message->reply(message: $html, parseMode: ParseMode::HTML);
        if ($seconds <= 0) return;

        $chatId = $message->chatId;
        $cmdMsgId = $message->id;
        \Amp\async(function () use ($sentMsg, $chatId, $cmdMsgId, $seconds) {
            \Amp\delay($seconds);
            try {
                $sentMsg->delete(revoke: true);
            } catch (\Throwable $e) {
                $this->logger('AutoDelete error: ' . $e->getMessage(), Logger::WARNING);
            }
            if ($chatId < 0) {
                $this->deleteChatMessages($chatId, [$cmdMsgId]);
            }
        });
    }

    // ==========================================================
    // Tabar Blacklist (.scam / .unscam / .scamlist / .check)
    // ==========================================================
    private const SCAM_LINE       = '--------------------------------';
    private const SCAM_LIST_LIMIT = 30;

    /** True when the value is a real blacklist record (not a scope/legacy container). */
    private function scamLooksLikeEntry(mixed $value): bool
    {
        if (!is_array($value)) return false;
        foreach (['id', 'username', 'cards', 'label', 'reason', 'added_at'] as $field) {
            if (array_key_exists($field, $value)) return true;
        }
        return false;
    }

    /** Drops containers/junk so the renderer only ever sees records. */
    private function scamCleanEntries(array $entries): array
    {
        $clean = [];
        foreach ($entries as $key => $entry) {
            if (!$this->scamLooksLikeEntry($entry)) continue;
            $clean[(string)$key] = (array)$entry;
        }
        return $clean;
    }

    /**
     * Reads scammers.json and understands both formats:
     *   v1: {"username": {...}, "414654354": {...}}
     *   v2: {"__v2": true, "legacy": {...}, "scopes": {"-100123": {...}}}
     */
    private function loadScamStore(): array
    {
        $raw   = $this->readJson(self::SCAM_FILE);
        $store = ['globals' => [], 'scopes' => []];

        if (empty($raw['__v2'])) {
            $store['globals'] = $this->scamCleanEntries($raw);
            return $store;
        }

        $legacy = is_array($raw['legacy'] ?? null) ? $raw['legacy'] : [];
        $store['globals'] = $this->scamCleanEntries($legacy);

        $scopes = is_array($raw['scopes'] ?? null) ? $raw['scopes'] : [];
        foreach ($scopes as $chatId => $entries) {
            if (!is_array($entries)) continue;
            $store['scopes'][(string)$chatId] = $this->scamCleanEntries($entries);
        }

        // records that older builds appended next to __v2/scopes → keep them as global
        foreach ($raw as $key => $value) {
            if (in_array((string)$key, ['__v2', 'legacy', 'scopes'], true)) continue;
            if ($this->scamLooksLikeEntry($value)) $store['globals'][(string)$key] = (array)$value;
        }

        return $store;
    }

    private function saveScamStore(array $store): void
    {
        $globals = $this->scamCleanEntries((array)($store['globals'] ?? []));

        $scopes = [];
        foreach ((array)($store['scopes'] ?? []) as $chatId => $entries) {
            $entries = $this->scamCleanEntries((array)$entries);
            if ($entries !== []) $scopes[(string)$chatId] = $entries;
        }

        $this->writeJson(self::SCAM_FILE, [
            '__v2'   => true,
            'legacy' => $globals === [] ? new \stdClass() : $globals,
            'scopes' => $scopes === [] ? new \stdClass() : $scopes,
        ]);
    }

    /** Stable identity of one record — used to never show the same person twice. */
    private function scamSignature(array $entry, string $key): string
    {
        if (!empty($entry['id'])) return 'id:' . (string)$entry['id'];

        if (!empty($entry['username'])) {
            return 'u:' . mb_strtolower(ltrim((string)$entry['username'], '@'), 'UTF-8');
        }

        if (!empty($entry['cards']) && is_array($entry['cards'])) {
            $first  = (string)reset($entry['cards']);
            $digits = preg_replace('/\D+/', '', $first);
            if ($digits !== '') return 'c:' . $digits;
        }

        return 'k:' . mb_strtolower($key, 'UTF-8');
    }

    /** Records visible in this chat: groups are strictly isolated to their own scope. */
    private function scamEntriesForChat(array $store, ?int $chatId): array
    {
        if ($chatId !== null && $chatId < 0) {
            $map = (array)($store['scopes'][(string)$chatId] ?? []);
        } else {
            $map = (array)($store['globals'] ?? []);
            if ($chatId !== null) {
                foreach ((array)($store['scopes'][(string)$chatId] ?? []) as $key => $entry) {
                    $map[(string)$key] = $entry;
                }
            }
        }

        $out  = [];
        $seen = [];
        foreach ($map as $key => $entry) {
            $sig = $this->scamSignature((array)$entry, (string)$key);
            if (isset($seen[$sig])) continue;
            $seen[$sig] = true;
            $out[(string)$key] = (array)$entry;
        }
        return $out;
    }

    private function scamStoreUpsert(array $store, int $chatId, string $key, array $entry): array
    {
        $sig      = $this->scamSignature($entry, $key);
        $scopeKey = (string)$chatId;

        $buckets = $chatId < 0
            ? ['scopes' => (array)($store['scopes'][$scopeKey] ?? [])]
            : ['globals' => (array)($store['globals'] ?? []), 'scopes' => (array)($store['scopes'][$scopeKey] ?? [])];

        foreach ($buckets as $kind => $entries) {
            foreach ($entries as $k => $e) {
                if (!$this->scamLooksLikeEntry($e)) continue;
                if ((string)$k !== $key && $this->scamSignature((array)$e, (string)$k) !== $sig) continue;

                unset($entries[$k]);
                $entries[$key] = $entry;
                if ($kind === 'globals') $store['globals'] = $entries;
                else $store['scopes'][$scopeKey] = $entries;
                return $store;
            }
        }

        $store['scopes'][$scopeKey][$key] = $entry;
        return $store;
    }

    private function scamStoreRemove(array $store, int $chatId, string $key): array
    {
        $scopeKey = (string)$chatId;
        unset($store['scopes'][$scopeKey][$key]);
        if ($chatId >= 0) {
            unset($store['globals'][$key]);
        }
        return $store;
    }

    private function scamEsc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function scamField(string $label, string $value): string
    {
        return $label . ': ' . ($value !== '' ? $value : '-') . "\n";
    }

    /** One clean, emoji-free block per record; only real data is printed. */
    private function renderScamEntry(int $index, string $key, array $entry): string
    {
        $username = trim((string)($entry['username'] ?? ''));
        $userId   = trim((string)($entry['id'] ?? ''));

        $cards = [];
        if (!empty($entry['cards']) && is_array($entry['cards'])) {
            foreach ($entry['cards'] as $card) {
                $card = trim((string)$card);
                if ($card !== '') $cards[] = $this->scamEsc($card);
            }
        }

        if ($username !== '') {
            $kind  = 'username';
            $title = '@' . $this->scamEsc($username);
        } elseif ($userId !== '') {
            $kind  = 'id';
            $title = 'ID ' . $this->scamEsc($userId);
        } elseif ($cards !== []) {
            $kind  = 'card';
            $title = 'کارت ' . $cards[0];
        } else {
            $kind  = 'label';
            $title = $this->scamEsc((string)($entry['label'] ?? $key));
        }

        $out = '<b>[' . $index . '] ' . $title . "</b>\n";

        if ($kind !== 'id' && $userId !== '') {
            $out .= $this->scamField('شناسه', '<code>' . $this->scamEsc($userId) . '</code>');
        }
        if ($kind !== 'username' && $username !== '') {
            $out .= $this->scamField('یوزرنیم', '@' . $this->scamEsc($username));
        }
        if ($kind !== 'card' && $cards !== []) {
            $wrapped = array_map(fn(string $c): string => '<code>' . $c . '</code>', $cards);
            $out .= $this->scamField('کارت', implode(' ، ', $wrapped));
        }
        $out .= $this->scamField('تاریخ ثبت', $this->scamEsc((string)($entry['added_at'] ?? '')));
        $out .= $this->scamField('دلیل', $this->scamEsc((string)($entry['reason'] ?? '')));
        return $out;
    }

    /** The whole list, newest first, separated by dashed lines. */
    private function renderScamList(array $entries, ?int $chatId): string
    {
        $line = self::SCAM_LINE;

        uasort($entries, function (array $a, array $b): int {
            $ta = strtotime((string)($a['added_at'] ?? '')) ?: 0;
            $tb = strtotime((string)($b['added_at'] ?? '')) ?: 0;
            return $tb <=> $ta;
        });

        $total = count($entries);
        $slice = array_slice($entries, 0, self::SCAM_LIST_LIMIT, true);

        $out  = "<b>لیست تبر</b>\n{$line}\n";
        $out .= "تعداد ثبت‌شده: <b>{$total}</b>\n";
        $out .= 'محدوده: ' . ($chatId !== null && $chatId < 0 ? 'عمومی + این گروه' : 'عمومی') . "\n";
        $out .= "{$line}\n";

        $i = 0;
        foreach ($slice as $key => $entry) {
            $i++;
            $out .= "\n" . $this->renderScamEntry($i, (string)$key, (array)$entry) . "{$line}\n";
        }

        if ($total > count($slice)) {
            $rest = $total - count($slice);
            $out .= "\nو {$rest} مورد دیگر ثبت شده است.\n";
        }

        $out .= "\n<b>ثبت:</b> <code>.scam @username دلیل</code> (ادمین)\n";
        $out .= "<b>حذف:</b> <code>.unscam @username</code> (ادمین)";
        return $out;
    }

    private function findScamEntry(array $scammers, ?int $senderId, string $text): ?array
    {
        $lowerText = strtolower($text);
        $digitsOnlyText = preg_replace('/[\s\-]+/', '', $lowerText);

        foreach ($scammers as $key => $entry) {
            if (!is_array($entry)) continue;

            if ($senderId !== null) {
                if ((string)$key === (string)$senderId || (isset($entry['id']) && (int)$entry['id'] === $senderId)) {
                    return [$key, $entry];
                }
            }

            // plain substring matching only for numeric identifiers (ids, card numbers);
            // usernames must appear as @name / t.me/name, otherwise ordinary words would match
            $plain = [];
            $names = [];
            $k = strtolower(ltrim((string)$key, '@'));
            if (ctype_digit($k)) $plain[] = $k; elseif ($k !== '') $names[] = $k;
            if (!empty($entry['id'])) $plain[] = (string)$entry['id'];
            if (!empty($entry['username'])) $names[] = strtolower(ltrim((string)$entry['username'], '@'));
            if (!empty($entry['cards']) && is_array($entry['cards'])) {
                foreach ($entry['cards'] as $c) {
                    $plain[] = (string)$c;
                }
            }

            foreach (array_unique($plain) as $cand) {
                if (strlen($cand) < 5) continue;
                if (str_contains($lowerText, $cand) || (ctype_digit($cand) && str_contains($digitsOnlyText, $cand))) {
                    return [$key, $entry];
                }
            }
            foreach (array_unique($names) as $name) {
                if (strlen($name) < 4) continue;
                if (preg_match('/(?<![a-z0-9_])(?:@|t\.me\/)' . preg_quote($name, '/') . '(?![a-z0-9_])/', $lowerText) === 1) {
                    return [$key, $entry];
                }
            }
        }
        return null;
    }

    private function parseScamIdentifiers(Message $message, string $args): array
    {
        $userId = null;
        $username = '';
        $cards = [];

        $replied = $message->getReply(Message::class);
        if ($replied !== null && $replied->senderId !== null) {
            $userId = $replied->senderId;
        }

        // Extract 16-digit card numbers (with optional spaces or dashes)
        $remaining = preg_replace_callback('/\b(?:\d{4}[\s\-]?){3}\d{4}\b/', function ($m) use (&$cards) {
            $digits = preg_replace('/\D+/', '', $m[0]);
            if (strlen($digits) === 16 && !in_array($digits, $cards, true)) {
                $cards[] = $digits;
            }
            return '';
        }, $args);

        // Extract @username and numeric user IDs
        $tokens = preg_split('/\s+/', trim((string)$remaining)) ?: [];
        $reasonParts = [];
        foreach ($tokens as $tok) {
            if ($tok === '') continue;
            if ($username === '' && preg_match('/^@[a-zA-Z0-9_]{4,}$/', $tok)) {
                $username = ltrim($tok, '@');
            } elseif ($userId === null && preg_match('/^\d{5,15}$/', $tok)) {
                $userId = (int)$tok;
            } else {
                $reasonParts[] = $tok;
            }
        }
        $reason = trim(implode(' ', $reasonParts));

        // Resolve missing ID or @username via Telegram if possible
        $lookup = $userId ?? ($username !== '' ? '@' . $username : null);
        if ($lookup !== null) {
            try {
                $info = $this->getInfo($lookup);
                $user = $info['User'] ?? null;
                if (is_array($user)) {
                    $userId = $user['id'] ?? $userId;
                    if ($username === '' && !empty($user['username'])) {
                        $username = (string)$user['username'];
                    }
                }
            } catch (\Throwable $e) {
                // Keep whatever was provided
            }
        }

        return [$userId, $username, $cards, $reason];
    }

    // private function checkIncomingForScammers(Message $message, string $text, ?int $senderId): void
    // {
    //     $scammers = $this->scamEntriesForChat($this->loadScamStore(), (int)$message->chatId);
    //     if ($scammers === []) return;

    //     $found = $this->findScamEntry($scammers, $senderId, $text);
    //     if ($found === null) return;

    //     [$matchedKey, $matchedEntry] = $found;
    //     $cooldownKey = $message->chatId . ':' . ($senderId ?? 0) . ':' . $matchedKey;
    //     $now = time();
    //     if (isset($this->scamAlertCooldown[$cooldownKey]) && ($now - $this->scamAlertCooldown[$cooldownKey]) < 60) {
    //         return;
    //     }
    //     $this->scamAlertCooldown[$cooldownKey] = $now;

    //     $line = self::SCAM_LINE;
    //     $out  = "<b>هشدار: این مشخصات در لیست تبر است</b>\n{$line}\n";
    //     $out .= $this->renderScamEntry(1, (string)$matchedKey, (array)$matchedEntry);
    //     $out .= "{$line}\n";
    //     $out .= "پیش از معامله، مشخصات طرف مقابل را با <code>.check</code> بررسی کنید.";
    //     $this->sendHtmlReply($message, $out);
    // }

    private function handleScamCommand(Message $message, string $cmd, string $args): void
    {
        $line     = self::SCAM_LINE;
        $chatId   = (int)$message->chatId;
        $store    = $this->loadScamStore();
        $scammers = $this->scamEntriesForChat($store, $chatId);

        if ($cmd === 'scamlist') {
            if ($scammers === []) {
                $this->sendHtmlReply($message, "<b>لیست تبر</b>\n{$line}\nهیچ موردی ثبت نشده است.");
                return;
            }
            $this->sendHtmlReply($message, $this->renderScamList($scammers, $chatId));
            return;
        }

        [$userId, $username, $cards, $reason] = $this->parseScamIdentifiers($message, $args);

        if ($userId === null && $username === '' && empty($cards)) {
            $this->sendHtmlReply(
                $message,
                "<b>دستور ناقص است</b>\n{$line}\n" .
                "با ریپلای: <code>.{$cmd} 6037991234567890 دلیل</code>\n" .
                "با یوزرنیم: <code>.{$cmd} @username دلیل</code>"
            );
            return;
        }

        if ($cmd === 'scam') {
            if ($username !== '' && $userId === null && empty($cards)) {
                $this->sendHtmlReply(
                    $message,
                    "<b>کاربر @{$this->scamEsc($username)} پیدا نشد</b>\n{$line}\n" .
                    "با ریپلای روی پیام شخص: <code>.scam 6037991234567890 دلیل</code>\n" .
                    "یا با یوزرنیم معتبر: <code>.scam @username دلیل</code>"
                );
                return;
            }
            if ($reason === '' && empty($cards)) {
                $this->sendHtmlReply(
                    $message,
                    "<b>دلیل یا شماره کارت وارد نشده است</b>\n{$line}\n" .
                    "<code>.scam @username دلیل</code>\n" .
                    "<code>.scam @username 6037991234567890 دلیل</code>"
                );
                return;
            }
        }

        $lookupText = trim(($username !== '' ? '@' . $username . ' ' : '') . implode(' ', $cards));
        $existing = $this->findScamEntry($scammers, $userId, $lookupText);

        if ($cmd === 'scam') {
            $primaryKey = $existing !== null
                ? (string)$existing[0]
                : ($userId !== null ? (string)$userId : ($username !== '' ? mb_strtolower($username, 'UTF-8') : (string)$cards[0]));

            $entry = $existing !== null ? (array)$existing[1] : [];
            if ($userId !== null) $entry['id'] = $userId;
            if ($username !== '') $entry['username'] = $username;
            $existingCards = is_array($entry['cards'] ?? null) ? $entry['cards'] : [];
            $entry['cards'] = array_values(array_unique(array_merge($existingCards, $cards)));
            $entry['label'] = $username !== '' ? '@' . $username : (string)($userId ?? ($entry['cards'][0] ?? $primaryKey));
            if ($reason !== '' || empty($entry['reason'])) {
                $entry['reason'] = $reason !== '' ? $reason : 'ثبت‌شده توسط ادمین';
            }
            $entry['added_at'] = $entry['added_at'] ?? date('Y-m-d H:i:s');

            $store = $this->scamStoreUpsert($store, $chatId, (string)$primaryKey, $entry);
            $this->saveScamStore($store);

            $total = count($this->scamEntriesForChat($store, $chatId));
            $this->sendHtmlReply(
                $message,
                "<b>در لیست تبر ثبت شد</b>\n{$line}\n" .
                $this->renderScamEntry(1, (string)$primaryKey, $entry) .
                "{$line}\n" .
                "تعداد کل: <b>{$total}</b>"
            );
            return;
        }

        if ($cmd === 'unscam') {
            if ($existing === null) {
                $this->sendHtmlReply($message, "<b>لیست تبر</b>\n{$line}\nاین مشخصات در لیست تبر نیست.");
                return;
            }

            $delKey = (string)$existing[0];
            $removed = (array)$existing[1];
            $store = $this->scamStoreRemove($store, $chatId, $delKey);
            $this->saveScamStore($store);

            $total = count($this->scamEntriesForChat($store, $chatId));
            $this->sendHtmlReply(
                $message,
                "<b>از لیست تبر حذف شد</b>\n{$line}\n" .
                $this->renderScamEntry(1, $delKey, $removed) .
                "{$line}\n" .
                "تعداد باقی‌مانده: <b>{$total}</b>"
            );
            return;
        }

        if ($cmd === 'check') {
            if ($existing !== null) {
                [$mKey, $mEntry] = $existing;
                $this->sendHtmlReply(
                    $message,
                    "<b>نتیجه بررسی: در لیست تبر است</b>\n{$line}\n" .
                    $this->renderScamEntry(1, (string)$mKey, (array)$mEntry) .
                    "{$line}\n" .
                    "با این مشخصات معامله نکنید."
                );
                return;
            }

            $reps = $this->readJson(self::REP_FILE);
            $chatReps = (array)($reps['chats'][(string)$message->chatId] ?? []);
            if ($userId !== null || $username !== '') {
                $repTarget = $userId !== null ? $userId : '@' . $username;
                [$repKey] = $this->resolveReputationIdentity($repTarget);
                $repEntry = $chatReps[$repKey] ?? [];
            } else {
                $repKey = $this->normalizeIdentifier($cards[0] ?? '');
                $repEntry = $chatReps[$repKey] ?? [];
            }
            $score  = (int)($repEntry['score'] ?? 0);
            $label  = $username !== '' ? '@' . $username : (string)($userId ?? ($cards[0] ?? '-'));

            $out  = "<b>نتیجه بررسی</b>\n{$line}\n";
            $out .= $this->scamField('مشخصات', $this->scamEsc($label));
            $out .= $this->scamField('وضعیت', 'در لیست تبر نیست');
            $out .= $this->scamField('امتیاز اعتبار', (string)$score . ' — ' . $this->repRankLabel($score));
            $out .= "{$line}";
            $this->sendHtmlReply($message, $out);
        }
    }

    // ==========================================================
    // Warn System (.warn / .unwarn / .clearwarns / .warns)
    // ==========================================================
    private function handleWarnCommand(Message $message, string $cmd, string $args): void
    {
        [$target, $reason] = $this->resolveTargetAndText($message, $args);
        if ($target === null) {
            $ex = $cmd === 'warn' ? ".warn @username دلیل (یا با ریپلای: .warn دلیل)" : ".{$cmd} @username (یا با ریپلای: .{$cmd})";
            $this->sendHtmlReply($message, "<b>دستور ناقص است. روش صحیح:</b>\n<code>{$ex}</code>");
            return;
        }

        $selfId = $this->getSelf()['id'] ?? null;
        if ($selfId !== null && (string)$target === (string)$selfId) {
            $this->replyBold($message, '❌ نمی‌توانید به خودتان اخطار بدهید.');
            return;
        }

        $warns = $this->readJson(self::WARN_FILE);
        $warnKey = $message->chatId . ':' . $this->normalizeIdentifier((string)$target);
        $entry = $warns[$warnKey] ?? ['count' => 0, 'reasons' => []];
        $label = htmlspecialchars((string)$target, ENT_QUOTES);

        if ($cmd === 'warns') {
            $count = (int)$entry['count'];
            if ($count === 0) {
                $this->replyBold($message, "✅ {$label} هیچ اخطاری ندارد.");
                return;
            }
            $out = "⚠️ <b>اخطارهای {$label}:</b> {$count}/" . self::MAX_WARNS . "\n";
            foreach ($entry['reasons'] as $i => $r) {
                $out .= ($i + 1) . ". " . htmlspecialchars((string)$r, ENT_QUOTES) . "\n";
            }
            $this->sendHtmlReply($message, $out);
            return;
        }

        if ($cmd === 'clearwarns') {
            unset($warns[$warnKey]);
            $this->writeJson(self::WARN_FILE, $warns);
            $this->replyBold($message, "✅ تمام اخطارهای {$label} پاک شد.");
            return;
        }

        if ($cmd === 'unwarn') {
            if ((int)$entry['count'] <= 0) {
                $this->replyBold($message, "{$label} اخطاری ندارد.");
                return;
            }
            $entry['count'] = max(0, (int)$entry['count'] - 1);
            array_pop($entry['reasons']);
            if ($entry['count'] === 0) {
                unset($warns[$warnKey]);
            } else {
                $warns[$warnKey] = $entry;
            }
            $this->writeJson(self::WARN_FILE, $warns);
            $this->replyBold($message, "✅ یک اخطار از {$label} کم شد ({$entry['count']}/" . self::MAX_WARNS . ").");
            return;
        }

        // .warn
        $entry['count'] = (int)$entry['count'] + 1;
        $entry['reasons'][] = $reason !== '' ? $reason : 'عدم رعایت قوانین گپ';
        $warns[$warnKey] = $entry;
        $this->writeJson(self::WARN_FILE, $warns);

        if ($entry['count'] >= self::MAX_WARNS) {
            try {
                $this->channels->editBanned(
                    channel: $message->chatId,
                    participant: $target,
                    banned_rights: [
                        '_' => 'chatBannedRights',
                        'until_date' => time() + 86400,
                        'send_messages' => true,
                        'send_media' => true,
                        'send_stickers' => true,
                        'send_gifs' => true,
                        'send_games' => true,
                        'send_inline' => true,
                        'embed_links' => true,
                        'send_polls' => true,
                        'send_photos' => true,
                        'send_videos' => true,
                        'send_roundvideos' => true,
                        'send_audios' => true,
                        'send_voices' => true,
                        'send_docs' => true,
                        'send_plain' => true,
                    ],
                );
                unset($warns[$warnKey]);
                $this->writeJson(self::WARN_FILE, $warns);
                $this->sendHtmlReply(
                    $message,
                    "🔇 <b>{$label}</b> به دلیل رسیدن به " . self::MAX_WARNS . " اخطار، به مدت <b>۲۴ ساعت میوت</b> شد."
                );
            } catch (\Throwable $e) {
                $this->replyBold($message, "⚠️ اخطار {$entry['count']}/" . self::MAX_WARNS . " ثبت شد، اما میوت خودکار خطا داد: " . htmlspecialchars($e->getMessage(), ENT_QUOTES));
            }
            return;
        }

        $reasonHtml = htmlspecialchars(end($entry['reasons']), ENT_QUOTES);
        $this->sendHtmlReply(
            $message,
            "⚠️ <b>اخطار به {$label}</b> ({$entry['count']}/" . self::MAX_WARNS . ")\n" .
            "<b>دلیل:</b> {$reasonHtml}"
        );
    }

    // ==========================================================
    // Reputation & Profile (.rep / .unrep / .profile)
    // ==========================================================
    private function resolveReputationIdentity($target): array
    {
        $userId = is_numeric($target) ? (string)$target : null;
        $username = '';
        $lookup = $userId !== null ? (int)$userId : (str_starts_with((string)$target, '@') ? (string)$target : '@' . (string)$target);

        try {
            $info = $this->getInfo($lookup);
            $user = $info['User'] ?? null;
            if (is_array($user)) {
                if (isset($user['id'])) $userId = (string)$user['id'];
                if (!empty($user['username'])) $username = strtolower((string)$user['username']);
            }
        } catch (\Throwable $e) {
            // If Telegram cannot resolve the target, retain the supplied identifier.
        }

        $legacyKey = $this->normalizeIdentifier((string)$target);
        if ($username === '' && !is_numeric($target)) $username = $legacyKey;
        $canonicalKey = $userId !== null ? $userId : $legacyKey;
        return [$canonicalKey, $legacyKey, $username, $userId];
    }

    /**
     * Splits a leading single-digit «amount» token off $text.
     * Returns [rest, amount]: amount = 0..5, null when there is no such token, -1 when the digit is out of range.
     * (Telegram ids and card numbers have many digits, so a single digit can only be an amount.)
     */
    private function takeRepAmount(string $text): array
    {
        $parts = preg_split('/\s+/u', trim($text), 2);
        $first = $this->normalizeDigits($parts[0] ?? '');
        if (preg_match('/^\d$/', $first) !== 1) {
            return [trim($text), null];
        }
        $n = (int)$first;
        return [trim($parts[1] ?? ''), ($n >= 0 && $n <= 5) ? $n : -1];
    }

    /**
     * Matter/antimatter rule: positive and negative points cancel each other out,
     * so a user never holds both positive and negative reputation at the same time.
     */
    private function ensureRepTotals(array $entry): array
    {
        $score = (int)($entry['score'] ?? 0);
        $entry['score'] = $score;
        $entry['pos']   = max(0, $score);
        $entry['neg']   = max(0, -$score);
        return $entry;
    }

    private function repUsage(string $cmd): string
    {
        return $cmd === 'rep'
            ? "<b>🟢 اعتبار مثبت از (0 تا 5):</b>\n<code>.rep 3 @username توضیح</code>\n(یا با ریپلای: <code>.rep 3</code> — بدون عدد = 1، عدد 0 = صفر کردن)"
            : "<b>🔴 اعتبار منفی از (0 تا 5):</b>\n<code>.unrep 2 @username دلیل</code>\n(یا با ریپلای: <code>.unrep 2</code> — بدون عدد = 1، عدد 0 = صفر کردن)";
    }

    private function handleRepCommand(Message $message, string $cmd, string $args): void
    {
        if ($cmd === 'negrep') $cmd = 'unrep';   // alias

        // 🟢/🔴 amount (0..5): either first (".rep 3 @user note", reply form ".rep 3 note")
        // or right after the target (".rep @user 3 note")
        $amount = null;
        if ($cmd === 'rep' || $cmd === 'unrep') {
            [$args, $amount] = $this->takeRepAmount($args);
        }
        [$target, $note] = $this->resolveTargetAndText($message, $args);
        if ($amount === null && ($cmd === 'rep' || $cmd === 'unrep') && $note !== '') {
            [$noteRest, $amountAfter] = $this->takeRepAmount($note);
            if ($amountAfter !== null) {
                $amount = $amountAfter;
                $note   = $noteRest;
            }
        }
        if ($amount === -1) {
            $this->sendHtmlReply($message, "❌ <b>عدد اعتبار باید از 0 تا 5 باشد.</b>\n\n" . $this->repUsage($cmd));
            return;
        }
        $amount ??= 1;

        if ($target === null && $cmd === 'profile') {
            $target = $message->senderId;
        }
        if ($target === null) {
            $this->sendHtmlReply($message, $this->repUsage($cmd === 'rep' ? 'rep' : 'unrep'));
            return;
        }

        $reps = $this->readJson(self::REP_FILE);
        $chatKey = (string)$message->chatId;
        $chatReps = (array)($reps['chats'][$chatKey] ?? []);
        [$key, , $username, $resolvedId] = $this->resolveReputationIdentity($target);

        $entry = isset($chatReps[$key]) && is_array($chatReps[$key])
            ? $chatReps[$key]
            : ['score' => 0, 'pos' => 0, 'neg' => 0];
        $entry = $this->ensureRepTotals($entry);

        $displayTarget = $username !== '' ? '@' . $username : (string)$target;
        $label = htmlspecialchars($displayTarget, ENT_QUOTES);

        if ($cmd === 'rep' || $cmd === 'unrep') {
            $selfId = $this->getSelf()['id'] ?? null;
            $actorId = $message->senderId;
            $resolvedTargetId = $resolvedId ?? (is_numeric($target) ? (string)$target : null);
            $actorIsOwner = !empty($message->out) || ($selfId !== null && $actorId !== null && (string)$actorId === (string)$selfId);
            if (!$actorIsOwner && (
                ($selfId !== null && $resolvedTargetId !== null && (string)$resolvedTargetId === (string)$selfId)
                || ($actorId !== null && $resolvedTargetId !== null && (string)$resolvedTargetId === (string)$actorId))) {
                $this->replyBold($message, '❌ نمی‌توانید به خودتان اعتبار مثبت یا منفی بدهید.');
                return;
            }
        }

        if ($cmd === 'rep') {
            $newScore = ($amount === 0) ? min(0, (int)$entry['score']) : ((int)$entry['score'] + $amount);
            $entry['score'] = $newScore;
            if ($username !== '') $entry['username'] = $username;
            $entry = $this->ensureRepTotals($entry);
            $reps['chats'][$chatKey][$key] = $entry;
            $this->writeJson(self::REP_FILE, $reps);
            $msg = $amount === 0
                ? "🟢 اعتبار مثبت {$label} روی 0 تنظیم شد. (مثبت: {$entry['pos']} | منفی: {$entry['neg']})"
                : "🟢 اعتبار مثبت (+{$amount}) برای {$label} ثبت شد. (مثبت: {$entry['pos']} | منفی: {$entry['neg']})";
            $this->replyBold($message, $msg);
            return;
        }

        if ($cmd === 'unrep') {
            $newScore = ($amount === 0) ? max(0, (int)$entry['score']) : ((int)$entry['score'] - $amount);
            $entry['score'] = $newScore;
            if ($username !== '') $entry['username'] = $username;
            $entry = $this->ensureRepTotals($entry);
            $reps['chats'][$chatKey][$key] = $entry;
            $this->writeJson(self::REP_FILE, $reps);
            $extra = $entry['score'] < 0 ? "\n⚠️ اعتبار این کاربر منفی است — در معامله احتیاط کنید." : '';
            $msg = $amount === 0
                ? "🔴 اعتبار منفی {$label} روی 0 تنظیم شد. (مثبت: {$entry['pos']} | منفی: {$entry['neg']})"
                : "🔴 اعتبار منفی (-{$amount}) برای {$label} ثبت شد. (مثبت: {$entry['pos']} | منفی: {$entry['neg']}){$extra}";
            $this->replyBold($message, $msg);
            return;
        }

        // .profile
        $scamStore = $this->loadScamStore();
        $scammers = $this->scamEntriesForChat($scamStore, (int)$message->chatId);
        $isScammer = $this->findScamEntry($scammers, is_numeric($target) ? (int)$target : null, (string)$target) !== null;
        $warns = $this->readJson(self::WARN_FILE);
        $warnCount = (int)($warns[$message->chatId . ':' . $key]['count'] ?? 0);
        $score = (int)$entry['score'];

        $status = $this->repRankLabel($score, $isScammer);
        $posBar = $this->repBar((int)$entry['pos']);
        $negBar = $this->repBar((int)$entry['neg']);
        $out = "<b>👤 پروفایل معامله:</b> <code>{$label}</code>\n" .
            "<b>وضعیت:</b> {$status}\n" .
            "🟢 <b>اعتبار مثبت (0 تا 5):</b> {$entry['pos']}/5  <code>{$posBar}</code>\n" .
            "🔴 <b>اعتبار منفی (0 تا 5):</b> {$entry['neg']}/5  <code>{$negBar}</code>\n" .
            "⚠️ <b>اخطارها در این گپ:</b> {$warnCount}/" . self::MAX_WARNS . "\n";

        $this->sendHtmlReply($message, $out);
    }

    private function repRankLabel(int $score, bool $isScammer = false, bool $withEmoji = true): string
    {
        if ($isScammer) return $withEmoji ? '🚨 در لیست تبر' : 'در لیست تبر';
        if ($score === 0) return $withEmoji ? '✅ عادی' : 'عادی';

        $clamped = max(-5, min(5, $score));
        $prefix = $withEmoji ? ($clamped > 0 ? '🟢 ' : '🔴 ') : '';
        $text = match ($clamped) {
            1  => 'دارای سابقه مثبت',
            2  => 'دارای تجربه و سابقه مطلوب',
            3  => 'دارای تجربه، سابقه و رفتار مناسب',
            4  => 'دارای تجربه، سابقه، رفتار مناسب و مسئولیت‌پذیری',
            5  => 'دارای تجربه، سابقه، رفتار مناسب، مسئولیت‌پذیری و پشتیبانی ممتاز',
            -1 => 'دارای سابقه منفی',
            -2 => 'دارای تجربه و سابقه نامطلوب',
            -3 => 'دارای تجربه، سابقه و رفتار نامناسب',
            -4 => 'دارای تجربه، سابقه، رفتار نامناسب و مسئولیت‌پذیری ضعیف',
            -5 => 'دارای سابقه، رفتار نامناسب، مسئولیت‌پذیری ضعیف و پشتیبانی نامطلوب',
        };
        return $prefix . $text;
    }

    private function repBar(int $value, int $max = 5): string
    {
        $filled = max(0, min($max, $value));
        return '[' . str_repeat('■', $filled) . str_repeat('□', $max - $filled) . ']';
    }

    private function handlePointsCommand(Message $message, string $args = ''): void
    {
        $filterArg = mb_strtolower(trim($args), 'UTF-8');
        $filter = 'all';
        if (in_array($filterArg, ['+', 'مثبت', 'pos'], true)) {
            $filter = 'pos';
        } elseif (in_array($filterArg, ['-', 'منفی', 'neg'], true)) {
            $filter = 'neg';
        }

        $reps = $this->readJson(self::REP_FILE);
        $chatReps = (array)($reps['chats'][(string)$message->chatId] ?? []);
        $rows = [];

        foreach ($chatReps as $key => $entry) {
            $keyStr = (string)$key;
            if (!is_array($entry) || str_starts_with($keyStr, '-')) {
                continue;
            }

            $normalized = $this->ensureRepTotals($entry);
            $score = (int)$normalized['score'];
            if ($score === 0) {
                continue;
            }
            if ($filter === 'pos' && $score <= 0) {
                continue;
            }
            if ($filter === 'neg' && $score >= 0) {
                continue;
            }

            $uname = trim((string)($entry['username'] ?? ''));
            $rows[] = [
                'key'      => $keyStr,
                'username' => $uname,
                'score'    => $score,
                'pos'      => (int)$normalized['pos'],
                'neg'      => (int)$normalized['neg'],
            ];
        }

        if (empty($rows)) {
            $emptyMsg = $filter === 'pos'
                ? 'هنوز کاربر با امتیاز مثبت ثبت نشده است.'
                : ($filter === 'neg' ? 'هیچ کاربری با امتیاز منفی ثبت نشده است.' : 'هنوز امتیازی برای کاربران ثبت نشده است.');
            $this->replyBold($message, $emptyMsg);
            return;
        }

        usort($rows, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $rows = array_slice($rows, 0, 30);

        $title = $filter === 'pos'
            ? 'لیست کاربران با امتیاز مثبت:'
            : ($filter === 'neg' ? 'لیست کاربران با امتیاز منفی:' : 'لیست امتیازات کاربران (از بیشترین به کمترین):');
        $out = "<b>{$title}</b>\n\n";
        foreach ($rows as $i => $row) {
            $rank = $i + 1;
            $keyStr = $row['key'];
            $uname = $row['username'];

            if ($uname !== '') {
                $userDisplay = '@' . htmlspecialchars(ltrim($uname, '@'), ENT_QUOTES);
            } elseif (ctype_digit($keyStr)) {
                $resolved = $this->getUserName((int)$keyStr);
                $userDisplay = str_starts_with($resolved, '@')
                    ? htmlspecialchars($resolved, ENT_QUOTES)
                    : "<a href=\"tg://user?id={$keyStr}\">" . htmlspecialchars($resolved, ENT_QUOTES) . "</a>";
            } else {
                $userDisplay = '<code>' . htmlspecialchars($keyStr, ENT_QUOTES) . '</code>';
            }

            $badge = $row['score'] > 0
                ? "🟢 +{$row['pos']}"
                : "🔴 -{$row['neg']}";
            $tier = $this->repRankLabel($row['score'], false, false);

            $out .= "<b>{$rank}.</b> {$userDisplay} | <b>{$badge}</b>\n    {$tier}\n\n";
        }

        $this->sendHtmlReply($message, $out);
    }

    // ==========================================================
    // Group Rules & Escrow (.rules / .setrules / .vaset / .setvaset)
    // ==========================================================
    private function handleGroupTextCommand(Message $message, string $key, string $args, bool $isSet): void
    {
        $texts = $this->readJson(self::GROUP_TEXTS_FILE);
        $chatKey = (string)$message->chatId;

        if ($isSet) {
            $content = trim($args);
            if ($content === '') {
                $replied = $message->getReply(Message::class);
                if ($replied !== null && trim((string)$replied->message) !== '') {
                    $content = trim((string)$replied->message);
                }
            }
            if ($content === '') {
                $this->sendHtmlReply(
                    $message,
                    "<b>دستور ناقص است. روش صحیح:</b>\n" .
                    "• <code>.setrules متن قوانین</code>\n" .
                    "• یا روی پیام قوانین ریپلای کنید و <code>.setrules</code> بزنید"
                );
                return;
            }
            $texts['chats'][$chatKey][$key] = $content;
            $this->writeJson(self::GROUP_TEXTS_FILE, $texts);
            $title = $key === 'rules' ? 'قوانین گپ' : 'لیست واسطه‌ها';
            $this->replyBold($message, "✅ {$title} ذخیره شد.");
            return;
        }

        $defaults = [
            'rules' => "📜 <b>قوانین گپ خرید و فروش جیمیل:</b>\n" .
                "۱. قبل از هر معامله با <code>.check</code> یا <code>.profile</code> طرف مقابل را بررسی کنید.\n" .
                "۲. حتماً با واسطه معتبر گپ معامله کنید؛ مسئولیت معامله بدون واسطه با خودتان است.\n" .
                "۳. ارسال لینک تبلیغاتی، اسپم و توهین ممنوع است (۳ اخطار = ۲۴ ساعت میوت).",
            'vaset' => "🤝 <b>واسطه‌های معتبر گپ:</b>\n" .
                "هنوز لیست واسطه‌ها تنظیم نشده است.\n" .
                "مالک سلف‌بات می‌تواند با دستور <code>.setvaset</code> (یا ریپلای روی پیام لیست) آن را ثبت کند.",
        ];

        $body = $texts['chats'][$chatKey][$key] ?? null;
        if ($body === null) {
            $this->sendHtmlReply($message, $defaults[$key]);
        } else {
            $header = $key === 'rules' ? "📜 <b>قوانین گپ:</b>\n\n" : "🤝 <b>واسطه‌های معتبر:</b>\n\n";
            $this->sendHtmlReply($message, $header . htmlspecialchars((string)$body, ENT_QUOTES));
        }
    }

    private function handleVasetCommand(Message $message, string $action, string $args): void
    {
        $texts = $this->readJson(self::GROUP_TEXTS_FILE);
        $chatKey = (string)$message->chatId;
        $list = is_array($texts['chats'][$chatKey]['vaset_list'] ?? null)
            ? array_values($texts['chats'][$chatKey]['vaset_list'])
            : [];

        if ($action === 'list') {
            if (empty($list)) {
                $this->sendHtmlReply(
                    $message,
                    "<b>واسطه‌های معتبر گپ:</b>\n" .
                    "هنوز واسطه‌ای ثبت نشده است.\n" .
                    "مالک می‌تواند با <code>.setvaset @username</code> یا ریپلای روی پیام کاربر، واسطه اضافه کند."
                );
                return;
            }

            $out = "<b>لیست واسطه‌های معتبر گپ:</b>\n\n";
            foreach ($list as $idx => $item) {
                $row = $idx + 1;
                $name = htmlspecialchars((string)($item['name'] ?? ''), ENT_QUOTES);
                $username = trim((string)($item['username'] ?? ''));
                $id = $item['id'] ?? null;
                $note = trim((string)($item['note'] ?? ''));

                if ($username !== '') {
                    $mention = '@' . htmlspecialchars($username, ENT_QUOTES);
                    if ($name !== '') {
                        $mention .= " ({$name})";
                    }
                } elseif ($id !== null) {
                    $displayName = $name !== '' ? $name : (string)$id;
                    $mention = "<a href=\"tg://user?id={$id}\">{$displayName}</a>";
                } else {
                    $mention = $name !== '' ? $name : 'نامشخص';
                }

                $out .= "<b>{$row}.</b> {$mention}";
                if ($note !== '') {
                    $out .= ' — ' . htmlspecialchars($note, ENT_QUOTES);
                }
                if ($id !== null) {
                    $out .= "\n    ID: <code>{$id}</code>";
                }
                $out .= "\n";
            }
            $this->sendHtmlReply($message, $out);
            return;
        }

        if ($action === 'del') {
            if (empty($list)) {
                $this->replyBold($message, 'لیست واسطه‌ها خالی است.');
                return;
            }

            $replied = $message->getReply(Message::class);
            if ($replied === null && ctype_digit($args)) {
                $index = (int)$args - 1;
                if (isset($list[$index])) {
                    $removed = $list[$index];
                    unset($list[$index]);
                    $texts['chats'][$chatKey]['vaset_list'] = array_values($list);
                    $this->writeJson(self::GROUP_TEXTS_FILE, $texts);
                    $removedLabel = htmlspecialchars((string)(!empty($removed['username']) ? '@' . $removed['username'] : ($removed['name'] ?? $removed['id'] ?? $args)), ENT_QUOTES);
                    $this->replyBold($message, "ردیف {$args} ({$removedLabel}) از لیست واسطه‌ها حذف شد.");
                    return;
                }
            }

            [$target] = $this->resolveTargetAndText($message, $args);
            if ($target === null) {
                $this->sendHtmlReply(
                    $message,
                    "<b>دستور ناقص است. روش صحیح:</b>\n" .
                    "• با شماره ردیف: <code>.delvaset 1</code>\n" .
                    "• با یوزرنیم/ریپلای: <code>.delvaset @username</code>"
                );
                return;
            }

            $norm = $this->normalizeIdentifier((string)$target);
            $newList = [];
            $found = false;
            foreach ($list as $item) {
                $itemId = isset($item['id']) ? (string)$item['id'] : '';
                $itemUser = isset($item['username']) ? strtolower((string)$item['username']) : '';
                if ($norm === $itemId || ($itemUser !== '' && $norm === $itemUser)) {
                    $found = true;
                    continue;
                }
                $newList[] = $item;
            }

            if (!$found) {
                $this->replyBold($message, 'این کاربر/ردیف در لیست واسطه‌ها پیدا نشد.');
                return;
            }

            $texts['chats'][$chatKey]['vaset_list'] = $newList;
            $this->writeJson(self::GROUP_TEXTS_FILE, $texts);
            $this->replyBold($message, htmlspecialchars((string)$target, ENT_QUOTES) . " از لیست واسطه‌ها حذف شد.");
            return;
        }

        // add (.setvaset)
        [$target, $note] = $this->resolveTargetAndText($message, $args);
        if ($target === null) {
            $this->sendHtmlReply(
                $message,
                "<b>دستور ناقص است. روش صحیح:</b>\n" .
                "• با یوزرنیم: <code>.setvaset @username توضیح اختیاری</code>\n" .
                "• یا روی پیام کاربر ریپلای کنید و <code>.setvaset</code> بزنید"
            );
            return;
        }

        $userId = is_int($target) ? $target : null;
        $username = (is_string($target) && str_starts_with($target, '@')) ? ltrim($target, '@') : '';
        $fullName = '';

        try {
            $info = $this->getInfo($target);
            $user = $info['User'] ?? null;
            if (is_array($user)) {
                $userId = $user['id'] ?? $userId;
                $username = (string)($user['username'] ?? $username);
                $fullName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            }
        } catch (\Throwable $e) {
            // Fall back to the provided target string/ID if getInfo cannot resolve it.
        }

        foreach ($list as $idx => $item) {
            $sameId = ($userId !== null && isset($item['id']) && (int)$item['id'] === (int)$userId);
            $sameUser = ($username !== '' && !empty($item['username']) && strtolower((string)$item['username']) === strtolower($username));
            if ($sameId || $sameUser) {
                $row = $idx + 1;
                $this->replyBold($message, "این واسطه از قبل در ردیف {$row} ثبت شده است.");
                return;
            }
        }

        $list[] = [
            'id'       => $userId,
            'username' => $username,
            'name'     => $fullName,
            'note'     => $note,
        ];
        $texts['chats'][$chatKey]['vaset_list'] = $list;
        $this->writeJson(self::GROUP_TEXTS_FILE, $texts);

        $row = count($list);
        $display = $username !== '' ? "@{$username}" : ($fullName !== '' ? $fullName : (string)$target);
        $this->replyBold($message, htmlspecialchars($display, ENT_QUOTES) . " در ردیف {$row} لیست واسطه‌ها ثبت شد.");
    }

    // ==========================================================
    // Staged Anti-Spam & Bad Words Filter
    // ==========================================================
    private function isGroupAdmin(int $chatId, int $userId): bool
    {
        $now = time();
        if (!isset($this->adminCache[$chatId]) || ($now - $this->adminCache[$chatId]['time']) > 60) {
            $ids = [];
            try {
                $res = $this->channels->getParticipants(
                    channel: $chatId,
                    filter: ['_' => 'channelParticipantsAdmins'],
                    offset: 0,
                    limit: 100,
                    hash: 0,
                );
                foreach ($res['participants'] ?? [] as $p) {
                    $uid = $p['user_id'] ?? null;
                    if ($uid !== null) {
                        $ids[(int)$uid] = true;
                    }
                }
            } catch (\Throwable $e) {
                // retry in ~10s instead of hammering the API on every message
                $this->adminCache[$chatId] = ['time' => $now - 50, 'ids' => [], 'failed' => true];
                return false;
            }
            $this->adminCache[$chatId] = ['time' => $now, 'ids' => $ids];
        }
        return isset($this->adminCache[$chatId]['ids'][$userId]);
    }

    private function isHttpUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1;
    }

    /** Blocks loopback/private/metadata IPs to prevent SSRF on the VPS. */
    private function isPublicHttpUrl(string $url): bool
    {
        if (!$this->isHttpUrl($url)) return false;
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower((string)$parts['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) return false;

        $ips = @gethostbynamel($host);
        if (is_array($ips)) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Strict allowlist for .yt / .ig URLs (https only, exact domain match, no private IPs). */
    private function isAllowedMediaUrl(string $url, array $allowedHosts): bool
    {
        if (!$this->isPublicHttpUrl($url)) return false;
        $parts = parse_url($url);
        if (!is_array($parts)) return false;
        if (strtolower((string)($parts['scheme'] ?? '')) !== 'https') return false;
        if (isset($parts['port']) && (int)$parts['port'] !== 443) return false;
        $host = strtolower((string)($parts['host'] ?? ''));
        return in_array($host, $allowedHosts, true);
    }

    /** Rate-limits heavy media/AI jobs to protect VPS CPU, RAM, and disk. */
    private function acquireHeavySlot(Message $message, bool $isFromMe, ?int $senderId): bool
    {
        if ($this->activeHeavyJobs >= 3) {
            $this->replyBold($message, 'در حال حاضر چند درخواست سنگین در حال پردازش است؛ لطفاً چند ثانیه صبر کنید.');
            return false;
        }
        if (!$isFromMe && $senderId !== null) {
            $now = time();
            $last = $this->heavyCooldown[$senderId] ?? 0;
            if (($now - $last) < 20) {
                $this->replyBold($message, 'لطفاً بین درخواست‌های دانلود/تصویر/ویس حداقل ۲۰ ثانیه صبر کنید.');
                return false;
            }
            $this->heavyCooldown[$senderId] = $now;
        }
        $this->activeHeavyJobs++;
        return true;
    }

    private function toolPath(string $name): string
    {
        $local = __DIR__ . '/bin/' . $name . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        if (is_file($local)) return $local;
        return $name;
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) return;
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    /**
     * Runs an external tool. stdout/stderr MUST be drained, otherwise a chatty child
     * (yt-dlp) blocks forever once the pipe buffer fills. Hard timeout kills it.
     */
    private function runProcess(array $cmd, float $timeout = 300.0): int
    {
        $process = Process::start($cmd);
        $out = \Amp\async(fn() => \Amp\ByteStream\buffer($process->getStdout()));
        $err = \Amp\async(fn() => \Amp\ByteStream\buffer($process->getStderr()));

        try {
            $code = $process->join(new \Amp\TimeoutCancellation($timeout));
        } catch (\Amp\CancelledException $e) {
            if ($process->isRunning()) $process->kill();
            throw new \RuntimeException('Download timed out.');
        } finally {
            try { $out->await(); $err->await(); } catch (\Throwable $e) {}
        }
        return $code;
    }

    private function deleteChatMessages(int $chatId, array $msgIds): bool
    {
        $msgIds = array_values(array_map('intval', $msgIds));
        if (empty($msgIds)) return true;
        try {
            if ($chatId < -1000000000000) {
                $this->channels->deleteMessages(channel: $chatId, id: $msgIds);
            } else {
                $this->messages->deleteMessages(revoke: true, id: $msgIds);
            }
            return true;
        } catch (\Throwable $e) {
            return false; // missing delete permissions etc.
        }
    }

    private function getBadWords(): array
    {
        $custom = $this->readJson(self::BADWORDS_FILE);
        $defaults = ['کیر', 'کص', 'کون', 'جنده', 'حرومزاده', 'مادرجنده', 'دیوث', 'لاشی', 'porn', 'xxx', 'nude'];
        return array_values(array_unique(array_merge($defaults, array_map('strval', $custom))));
    }

    private function handleBadWordsCommand(Message $message, string $cmd, string $arg): void
    {
        $custom = array_values(array_map('strval', $this->readJson(self::BADWORDS_FILE)));

        if ($cmd === 'badwords') {
            $all = $this->getBadWords();
            $list = implode('، ', array_map(fn($w) => htmlspecialchars($w, ENT_QUOTES), $all));
            $this->sendHtmlReply($message, "<b>لیست کلمات ممنوعه:</b>\n{$list}");
            return;
        }

        $word = mb_strtolower(trim($arg), 'UTF-8');
        if ($word === '') {
            $this->sendHtmlReply($message, "<b>دستور ناقص است. روش صحیح:</b>\n<code>.{$cmd} کلمه_ممنوعه</code>");
            return;
        }

        if ($cmd === 'addbad') {
            if (!in_array($word, $custom, true)) {
                $custom[] = $word;
                $this->writeJson(self::BADWORDS_FILE, $custom);
            }
            $this->replyBold($message, "کلمه به لیست فیلتر اضافه شد.");
            return;
        }

        if ($cmd === 'delbad') {
            $idx = array_search($word, $custom, true);
            if ($idx === false) {
                $this->replyBold($message, 'این کلمه در لیست سفارشی پیدا نشد.');
                return;
            }
            unset($custom[$idx]);
            $this->writeJson(self::BADWORDS_FILE, array_values($custom));
            $this->replyBold($message, 'کلمه از لیست سفارشی حذف شد.');
        }
    }

    private function checkGroupAntiSpam(Message $message, string $text, ?int $senderId): bool
    {
        if (!$this->antiSpamEnabled || $senderId === null || $message->chatId >= 0) {
            return false;
        }
        if ($this->isGroupAdmin($message->chatId, $senderId)) {
            return false;
        }
        // admin list couldn't be loaded → we can't tell admins from members: don't moderate blindly
        if (!empty($this->adminCache[$message->chatId]['failed'])) {
            return false;
        }

        $now = time();
        $key = $message->chatId . ':' . $senderId;
        $reason = null;

        // 1. Check bad words (whole-word match to avoid false positives)
        $lowerText = mb_strtolower($text, 'UTF-8');
        foreach ($this->getBadWords() as $badWord) {
            if ($badWord !== '' && preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($badWord, '/') . '(?![\p{L}\p{N}_])/iu', $lowerText)) {
                $reason = 'ارسال الفاظ نامناسب';
                break;
            }
        }

        // 2. Check flood / repeated spam
        $entries = $this->antiSpamTracker[$key] ?? [];
        $entries = array_values(array_filter($entries, fn($e) => ($now - $e['time']) <= 25));
        $entries[] = ['time' => $now, 'msg_id' => $message->id, 'hash' => md5($lowerText)];
        $this->antiSpamTracker[$key] = $entries;

        if ($reason === null) {
            $recentWindow = array_filter($entries, fn($e) => ($now - $e['time']) <= self::ANTISPAM_WINDOW);
            if (count($recentWindow) >= self::ANTISPAM_LIMIT) {
                $reason = 'ارسال پیام‌های رگباری (اسپم)';
            } elseif (mb_strlen($lowerText, 'UTF-8') >= 4) {
                $sameCount = count(array_filter($entries, fn($e) => $e['hash'] === md5($lowerText)));
                if ($sameCount >= 5) {
                    $reason = 'تکرار پیام یکسان';
                }
            }
        }

        if ($reason === null) {
            return false;
        }

        // Delete current & recent spam messages from this user
        $idsToDelete = array_unique(array_map(fn($e) => $e['msg_id'], $entries));
        $this->deleteChatMessages($message->chatId, $idsToDelete);
        $this->antiSpamTracker[$key] = [];

        // Advance stage (reset if last violation was > 1 hour ago)
        $stageInfo = $this->antiSpamStages[$key] ?? ['stage' => 0, 'last' => 0];
        if (($now - $stageInfo['last']) > 3600) {
            $stageInfo['stage'] = 0;
        }
        $stage = min(3, $stageInfo['stage'] + 1);
        $this->antiSpamStages[$key] = ['stage' => $stage, 'last' => $now];

        $userLink = "<a href=\"tg://user?id={$senderId}\">{$senderId}</a>";

        if ($stage === 1) {
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => "<b>آنتی‌اسپم (مرحله 1/3):</b> کاربر {$userLink}، {$reason} ممنوع است. در صورت تکرار میوت می‌شوید.",
                'parse_mode' => 'HTML',
            ]);
            return true;
        }

        if ($stage === 2) {
            try {
                $this->channels->editBanned(
                    channel: $message->chatId,
                    participant: $senderId,
                    banned_rights: [
                        '_' => 'chatBannedRights',
                        'until_date' => $now + 600,
                        'send_messages' => true, 'send_media' => true, 'send_stickers' => true,
                        'send_gifs' => true, 'send_games' => true, 'send_inline' => true,
                        'embed_links' => true, 'send_polls' => true, 'send_photos' => true,
                        'send_videos' => true, 'send_roundvideos' => true, 'send_audios' => true,
                        'send_voices' => true, 'send_docs' => true, 'send_plain' => true,
                    ],
                );
                $this->messages->sendMessage([
                    'peer' => $message->chatId,
                    'message' => "<b>آنتی‌اسپم (مرحله 2/3):</b> کاربر {$userLink} به دلیل {$reason} به مدت 10 دقیقه میوت شد.",
                    'parse_mode' => 'HTML',
                ]);
            } catch (\Throwable $e) {
                $this->logger('AntiSpam mute error: ' . $e->getMessage(), Logger::WARNING);
            }
            return true;
        }

        // Stage 3: Ban
        try {
            $this->channels->editBanned(
                channel: $message->chatId,
                participant: $senderId,
                banned_rights: [
                    '_' => 'chatBannedRights',
                    'until_date' => 0,
                    'view_messages' => true,
                ],
            );
            unset($this->antiSpamStages[$key]);
            $this->messages->sendMessage([
                'peer' => $message->chatId,
                'message' => "<b>آنتی‌اسپم (مرحله 3/3):</b> کاربر {$userLink} به دلیل تکرار {$reason} از گروه بن شد.",
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable $e) {
            $this->logger('AntiSpam ban error: ' . $e->getMessage(), Logger::WARNING);
        }
        return true;
    }

    // ==========================================================
    // Admin Anti-Betrayal (Anti-Raid)
    // ==========================================================
    #[Handler]
    public function handleParticipantUpdate(ChannelParticipant $update): void
    {
        if (!$this->antiRaidEnabled) return;
        if (!($update->newParticipant instanceof Banned)) return;

        // mutes (restrictions) also arrive as «Banned» — only real bans/kicks count
        if (($update->newParticipant->bannedRights->viewMessages ?? null) === false) return;

        $actorId = $update->actorId;
        $userId = $update->userId;
        if (!is_int($actorId) || $actorId <= 0) return;
        if ($actorId === $userId) return;

        $selfId = $this->getSelf()['id'] ?? null;
        if ($selfId !== null && $actorId === $selfId) return;

        $chatId = $update->chatId > 0 ? (int)('-100' . $update->chatId) : $update->chatId;
        if (!$this->isAllowedGroup($chatId)) return;
        $key = $chatId . ':' . $actorId;
        $now = time();

        $timestamps = $this->antiRaidTracker[$key] ?? [];
        $timestamps = array_values(array_filter($timestamps, fn($t) => ($now - $t) <= self::ANTIRAID_WINDOW));
        $timestamps[] = $now;
        $this->antiRaidTracker[$key] = $timestamps;

        if (count($timestamps) < self::ANTIRAID_LIMIT) {
            return;
        }

        $count = count($timestamps);
        $this->antiRaidTracker[$key] = [];
        unset($this->adminCache[$chatId]);

        $demoteStatus = 'عزل ادمین انجام شد.';
        try {
            $this->channels->editAdmin(
                channel: $chatId,
                user_id: $actorId,
                admin_rights: [
                    '_' => 'chatAdminRights',
                    'change_info' => false,
                    'post_messages' => false,
                    'edit_messages' => false,
                    'delete_messages' => false,
                    'ban_users' => false,
                    'invite_users' => false,
                    'pin_messages' => false,
                    'add_admins' => false,
                    'anonymous' => false,
                    'manage_call' => false,
                    'other' => false,
                    'manage_topics' => false,
                    'post_stories' => false,
                    'edit_stories' => false,
                    'delete_stories' => false,
                ],
                rank: '',
            );
        } catch (\Throwable $e) {
            $demoteStatus = 'عزل خودکار انجام نشد (' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . ')';
        }

        $actorLink = "<a href=\"tg://user?id={$actorId}\">{$actorId}</a>";
        $alertText = "<b>هشدار ضد خیانت!</b>\n" .
            "ادمین {$actorLink} در کمتر از " . self::ANTIRAID_WINDOW . " ثانیه، {$count} عضو را بن/کیک کرد.\n" .
            "<b>وضعیت:</b> {$demoteStatus}";

        try {
            $this->messages->sendMessage([
                'peer' => $chatId,
                'message' => $alertText,
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable $e) {
            // Ignore send error
        }

        if ($selfId !== null) {
            try {
                $this->messages->sendMessage([
                    'peer' => $selfId,
                    'message' => $alertText . "\n<b>گروه:</b> <code>{$chatId}</code>",
                    'parse_mode' => 'HTML',
                ]);
            } catch (\Throwable $e) {
                // Ignore DM error
            }
        }
    }

    // ==========================================================
    // Allowed Groups (.addgroup / .delgroup / .groups)
    // ==========================================================
    private function isAllowedGroup(int $chatId): bool
    {
        $groups = $this->readJson(self::ALLOWED_GROUPS_FILE);
        return in_array($chatId, array_map('intval', $groups), true);
    }

    private function handleAllowedGroupCommand(Message $message, string $cmd, string $args): void
    {
        $groups = array_values(array_unique(array_map('intval', $this->readJson(self::ALLOWED_GROUPS_FILE))));

        if ($cmd === 'groups') {
            if (empty($groups)) {
                $this->sendHtmlReply(
                    $message,
                    "<b>هیچ گروهی ثبت نشده است.</b>\n" .
                    "برای فعال‌سازی در گروه موردنظر، داخل همان گروه <code>.addgroup</code> بزنید."
                );
                return;
            }
            $out = "<b>گروه‌های مجاز (آنتی‌اسپم، ضدخیانت و مدیریت):</b>\n\n";
            foreach ($groups as $i => $gid) {
                $out .= ($i + 1) . ". <code>{$gid}</code>\n";
            }
            $this->sendHtmlReply($message, $out);
            return;
        }

        $targetId = $args !== '' && preg_match('/^-?\d+$/', $args) ? (int)$args : $message->chatId;
        if ($targetId >= 0) {
            $this->sendHtmlReply(
                $message,
                "<b>دستور ناقص یا چت نامعتبر است.</b>\n" .
                "این دستور را داخل خود گروه بزنید یا آیدی گروه را بدهید: <code>.{$cmd} -1001234567890</code>"
            );
            return;
        }

        if ($cmd === 'addgroup') {
            if (in_array($targetId, $groups, true)) {
                $this->replyBold($message, "گروه {$targetId} از قبل در لیست مجاز است.");
                return;
            }
            $groups[] = $targetId;
            $this->writeJson(self::ALLOWED_GROUPS_FILE, $groups);
            $this->replyBold($message, "گروه {$targetId} فعال شد. آنتی‌اسپم، ضدخیانت و دستورات ادمین‌ها فقط در گروه‌های مجاز کار می‌کنند.");
            return;
        }

        if ($cmd === 'delgroup') {
            $idx = array_search($targetId, $groups, true);
            if ($idx === false) {
                $this->replyBold($message, "گروه {$targetId} در لیست مجاز نبود.");
                return;
            }
            unset($groups[$idx]);
            $this->writeJson(self::ALLOWED_GROUPS_FILE, array_values($groups));
            $this->replyBold($message, "گروه {$targetId} از لیست مجاز حذف شد.");
        }
    }

    // ==========================================================
    // Admin Action Logs (.loga - Owner Only)
    // ==========================================================
    private function logAdminAction(Message $message, ?int $actorId, string $command): void
    {
        $logs = $this->readJson(self::ADMIN_LOG_FILE);
        $logs[] = [
            'time'    => date('Y-m-d H:i:s'),
            'chat_id' => $message->chatId,
            'admin'   => $actorId ?? 0,
            'command' => mb_substr($command, 0, 200),
        ];
        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }
        $this->writeJson(self::ADMIN_LOG_FILE, $logs);
    }

    private function handleAdminLogCommand(Message $message, string $args): void
    {
        if (strtolower($args) === 'clear') {
            $this->writeJson(self::ADMIN_LOG_FILE, []);
            $this->replyBold($message, 'لاگ دستورات ادمین‌ها پاک شد.');
            return;
        }

        $logs = $this->readJson(self::ADMIN_LOG_FILE);
        if (empty($logs)) {
            $this->replyBold($message, 'هنوز لاگی از دستورات ادمین‌ها ثبت نشده است.');
            return;
        }

        $limit = ctype_digit($args) ? max(1, min(50, (int)$args)) : 20;
        $recent = array_reverse(array_slice($logs, -$limit));

        $out = "<b>گزارش دستورات ادمین‌ها (آخرین " . count($recent) . " مورد):</b>\n\n";
        foreach ($recent as $i => $entry) {
            $num = $i + 1;
            $adminId = $entry['admin'] ?? 0;
            $chatId = $entry['chat_id'] ?? 0;
            $cmd = htmlspecialchars((string)($entry['command'] ?? ''), ENT_QUOTES);
            $time = htmlspecialchars((string)($entry['time'] ?? ''), ENT_QUOTES);
            $adminLink = $adminId > 0 ? "<a href=\"tg://user?id={$adminId}\">{$adminId}</a>" : 'نامشخص';
            $out .= "<b>{$num}.</b> ادمین: {$adminLink} | گپ: <code>{$chatId}</code>\n" .
                "    دستور: <code>{$cmd}</code>\n" .
                "    زمان: {$time}\n";
        }
        $this->sendHtmlReply($message, $out);
    }

    // ==========================================================
    // Auto-Delete Timer (Self-Bot + DigiBot) & User Lookup
    // ==========================================================
    private function getAutoDeleteConfig(): array
    {
        $cfg = $this->readJson(self::AUTODEL_FILE);
        $ids = array_merge(self::DEFAULT_AUTODEL_BOT_IDS, (array)($cfg['digibot_ids'] ?? []));
        return [
            'enabled'     => isset($cfg['enabled']) ? (bool)$cfg['enabled'] : true,
            'seconds'     => max(5, min(3600, (int)($cfg['seconds'] ?? 30))),
            'digibot_ids' => array_values(array_unique(array_map('intval', $ids))),
        ];
    }

    private function scheduleMessageDelete(int $chatId, array $msgIds, int $seconds): void
    {
        $msgIds = array_values(array_filter(array_map('intval', $msgIds), fn($id) => $id > 0));
        if (empty($msgIds) || $seconds <= 0) return;

        \Amp\async(function () use ($chatId, $msgIds, $seconds) {
            \Amp\delay((float)$seconds);
            $this->deleteChatMessages($chatId, $msgIds);
        });
    }

    private function isDigiBot(int $senderId): bool
    {
        $cfg = $this->getAutoDeleteConfig();
        if (in_array($senderId, $cfg['digibot_ids'], true)) {
            return true;
        }

        $now = time();
        if (isset($this->digiBotCache[$senderId]) && ($now - $this->digiBotCache[$senderId]['time']) < 3600) {
            return $this->digiBotCache[$senderId]['is_digi'];
        }

        $isDigi = false;
        try {
            $info = $this->getInfo($senderId);
            $user = $info['User'] ?? null;
            if (is_array($user) && !empty($user['bot'])) {
                $uname = strtolower((string)($user['username'] ?? ''));
                $fname = mb_strtolower((string)($user['first_name'] ?? ''), 'UTF-8');
                $isDigi = str_contains($uname, 'digi') || str_contains($fname, 'digi') || str_contains($fname, 'دیجی');
            }
        } catch (\Throwable $e) {
            // ignore
        }

        $this->digiBotCache[$senderId] = ['is_digi' => $isDigi, 'time' => $now];
        return $isDigi;
    }

    private function handleAutoDeleteCommand(Message $message, string $args): void
    {
        $cfg = $this->getAutoDeleteConfig();
        $arg = strtolower(trim($this->normalizeDigits($args)));

        if ($arg === 'on') {
            $cfg['enabled'] = true;
            $this->writeJson(self::AUTODEL_FILE, $cfg);
            $this->replyBold($message, "حذف خودکار پیام‌های ربات و دیجی‌بات فعال شد (تایمر: {$cfg['seconds']} ثانیه).");
            return;
        }

        if ($arg === 'off') {
            $cfg['enabled'] = false;
            $this->writeJson(self::AUTODEL_FILE, $cfg);
            $this->replyBold($message, 'حذف خودکار پیام‌های ربات و دیجی‌بات غیرفعال شد.');
            return;
        }

        if (preg_match('/^(\d+)(s|m)?$/i', $arg, $m)) {
            $val = (int)$m[1];
            if (($m[2] ?? '') === 'm') $val *= 60;
            $val = max(5, min(3600, $val));
            $cfg['seconds'] = $val;
            $cfg['enabled'] = true;
            $this->writeJson(self::AUTODEL_FILE, $cfg);
            $this->replyBold($message, "تایمر حذف خودکار روی {$val} ثانیه تنظیم و فعال شد.");
            return;
        }

        $state = $cfg['enabled'] ? 'فعال' : 'غیرفعال';
        $bots = empty($cfg['digibot_ids']) ? 'تشخیص خودکار (digi/دیجی)' : implode('، ', $cfg['digibot_ids']);
        $this->sendHtmlReply(
            $message,
            "<b>تنظیمات حذف خودکار:</b>\n" .
            "• وضعیت: <b>{$state}</b>\n" .
            "• تایمر: <b>{$cfg['seconds']} ثانیه</b>\n" .
            "• آیدی‌های دیجی‌بات: <code>" . htmlspecialchars($bots, ENT_QUOTES) . "</code>\n\n" .
            "<b>دستورات:</b>\n" .
            "<code>.autodel on</code> | <code>.autodel off</code> | <code>.autodel 30</code>\n" .
            "<code>.digibot @bot</code> (ثبت یا حذف آیدی دیجی‌بات)",
            false
        );
    }

    private function handleDigiBotCommand(Message $message, string $args): void
    {
        $cfg = $this->getAutoDeleteConfig();
        $arg = trim($args);

        if (strtolower($arg) === 'list') {
            if (empty($cfg['digibot_ids'])) {
                $this->replyBold($message, 'آیدی دستی برای دیجی‌بات ثبت نشده است (تشخیص خودکار فعال است).');
                return;
            }
            $this->replyBold($message, 'آیدی‌های ثبت‌شده دیجی‌بات: ' . implode('، ', $cfg['digibot_ids']));
            return;
        }

        $targetId = null;
        $replied = $message->getReply(Message::class);
        if ($replied !== null && $replied->senderId !== null) {
            $targetId = (int)$replied->senderId;
        } elseif ($arg !== '') {
            if (ctype_digit($arg)) {
                $targetId = (int)$arg;
            } else {
                try {
                    $info = $this->getInfo($arg);
                    $id = $info['User']['id'] ?? $info['bot_api_id'] ?? null;
                    if (is_numeric($id)) $targetId = (int)$id;
                } catch (\Throwable $e) {
                    // unknown
                }
            }
        }

        if ($targetId === null || $targetId <= 0) {
            $this->sendHtmlReply($message, "<b>روش استفاده:</b>\n• روی پیام دیجی‌بات ریپلای کنید و <code>.digibot</code> بزنید\n• یا <code>.digibot @DigiBot</code> / <code>.digibot 123456789</code>");
            return;
        }

        $idx = array_search($targetId, $cfg['digibot_ids'], true);
        if ($idx !== false) {
            unset($cfg['digibot_ids'][$idx]);
            $cfg['digibot_ids'] = array_values($cfg['digibot_ids']);
            $this->writeJson(self::AUTODEL_FILE, $cfg);
            unset($this->digiBotCache[$targetId]);
            $this->replyBold($message, "آیدی {$targetId} از لیست دیجی‌بات حذف شد.");
            return;
        }

        $cfg['digibot_ids'][] = $targetId;
        $this->writeJson(self::AUTODEL_FILE, $cfg);
        $this->digiBotCache[$targetId] = ['is_digi' => true, 'time' => time()];
        $this->replyBold($message, "آیدی {$targetId} به عنوان دیجی‌بات ثبت شد و پیام‌هایش بعد از {$cfg['seconds']} ثانیه حذف می‌شوند.");
    }

    private function handleLookupUserCommand(Message $message, string $args): void
    {
        $clean = trim($this->normalizeDigits($args));
        $target = null;

        if ($clean !== '') {
            $target = ctype_digit($clean) ? (int)$clean : $clean;
        } else {
            $replied = $message->getReply(Message::class);
            if ($replied !== null && $replied->senderId !== null) {
                $target = (int)$replied->senderId;
            }
        }

        if ($target === null) {
            $this->sendHtmlReply(
                $message,
                "<b>دستور ناقص است. روش صحیح:</b>\n" .
                "• <code>.user 123456789</code>\n" .
                "• یا روی پیام کاربر ریپلای کنید و <code>.user</code> بزنید"
            );
            return;
        }

        try {
            $info = $this->getInfo($target);
            $user = $info['User'] ?? null;
            if (!is_array($user)) {
                $this->replyBold($message, 'اطلاعاتی برای این آیدی پیدا نشد.');
                return;
            }

            $uid = $user['id'] ?? $target;
            $uname = trim((string)($user['username'] ?? ''));
            $fullName = trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? ''));
            $isBot = !empty($user['bot']);

            $unameText = $uname !== '' ? '@' . htmlspecialchars($uname, ENT_QUOTES) : 'ندارد';
            $nameText = $fullName !== '' ? htmlspecialchars($fullName, ENT_QUOTES) : 'ندارد';
            $typeText = $isBot ? 'ربات (Bot)' : 'کاربر عادی';

            $this->sendHtmlReply(
                $message,
                "<b>مشخصات کاربر:</b>\n" .
                "• نام: {$nameText}\n" .
                "• یوزرنیم: {$unameText}\n" .
                "• آیدی عددی: <code>{$uid}</code>\n" .
                "• نوع: {$typeText}\n" .
                "• لینک: <a href=\"tg://user?id={$uid}\">مشاهده پروفایل</a>"
            );
        } catch (\Throwable $e) {
            $this->replyBold($message, 'خطا در پیدا کردن کاربر: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
        }
    }

    // ==========================================================
    // Sleep Mode (.imsleep / .imwokeup)
    // ==========================================================
    private function getSleepState(): array
    {
        $state = $this->readJson(self::SLEEP_FILE);
        return [
            'active'     => !empty($state['active']),
            'started_at' => (int)($state['started_at'] ?? 0),
            'msg_count'  => (int)($state['msg_count'] ?? 0),
            'senders'    => is_array($state['senders'] ?? null) ? $state['senders'] : [],
        ];
    }

    private function handleSleepCommand(Message $message, bool $enable): void
    {
        if ($enable) {
            $this->sleepCooldown = [];
            $this->writeJson(self::SLEEP_FILE, [
                'active'     => true,
                'started_at' => time(),
                'msg_count'  => 0,
                'senders'    => [],
            ]);
            $this->replyBold($message, "حالت خواب فعال شد.\nپاسخ خودکار: «" . self::SLEEP_REPLY_TEXT . "»");
            return;
        }

        $state = $this->getSleepState();
        $sendersCount = count($state['senders']);
        $msgCount = (int)$state['msg_count'];
        $this->sleepCooldown = [];
        $this->writeJson(self::SLEEP_FILE, [
            'active'     => false,
            'started_at' => 0,
            'msg_count'  => 0,
            'senders'    => [],
        ]);
        $this->replyBold($message, "بیدار شدی! حالت خواب غیرفعال شد.\nدر این مدت {$sendersCount} نفر ({$msgCount} پیام) برایت پیام فرستادند.");
    }

    private function handleSleepIncoming(Message $message, string $text, int $selfId, ?int $senderId): void
    {
        if ($senderId === null || $senderId <= 0 || $senderId === $selfId) return;

        $state = $this->getSleepState();
        if (!$state['active']) return;

        $isPv = ($message->chatId > 0);
        $triggerType = '';

        if ($isPv) {
            $triggerType = 'پیام در پیوی';
        } else {
            // Check reply to owner
            try {
                $replied = $message->getReply(Message::class);
                if ($replied !== null && $replied->senderId === $selfId) {
                    $triggerType = 'ریپلای روی پیام شما در گروه';
                }
            } catch (\Throwable $e) {
                // ignore
            }

            // Check mention / tag of owner
            if ($triggerType === '') {
                $myUsername = strtolower((string)($this->getSelf()['username'] ?? ''));
                $mentioned = false;
                if ($myUsername !== '' && $text !== '' && preg_match('/@' . preg_quote($myUsername, '/') . '\b/i', $text)) {
                    $mentioned = true;
                }
                if (!$mentioned) {
                    foreach ($message->entities as $entity) {
                        if ($entity instanceof MentionName && $entity->userId === $selfId) {
                            $mentioned = true;
                            break;
                        }
                    }
                }
                if (!$mentioned) return;
                $triggerType = 'تگ / منشن شما در گروه';
            }
        }

        // Ignore bots so we never create a bot-to-bot reply loop
        $senderName = "کاربر {$senderId}";
        $senderUsername = '';
        try {
            $info = $this->getInfo($senderId);
            $user = $info['User'] ?? null;
            if (is_array($user)) {
                if (!empty($user['bot'])) return;
                $senderUsername = trim((string)($user['username'] ?? ''));
                $full = trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? ''));
                if ($full !== '') $senderName = $full;
            }
        } catch (\Throwable $e) {
            // proceed with fallback name
        }

        // 1. Send sleep auto-reply at most once every 30 minutes per (chat, sender)
        $now = time();
        $cdKey = $message->chatId . ':' . $senderId;
        if (!isset($this->sleepCooldown[$cdKey]) || ($now - $this->sleepCooldown[$cdKey]) >= self::SLEEP_COOLDOWN_SEC) {
            $this->sleepCooldown[$cdKey] = $now;
            try {
                $sentReply = $message->reply(message: self::SLEEP_REPLY_TEXT);
                if (!$isPv) {
                    \Amp\async(function () use ($sentReply) {
                        \Amp\delay(30.0);
                        try {
                            $sentReply->delete(revoke: true);
                        } catch (\Throwable $e) {
                            // ignore
                        }
                    });
                }
            } catch (\Throwable $e) {
                $this->logger('Sleep auto-reply error: ' . $e->getMessage(), Logger::WARNING);
            }
        }

        // 2. Update stats & forward a clear, structured card to Saved Messages
        $state['msg_count'] = (int)$state['msg_count'] + 1;
        $state['senders'][(string)$senderId] = true;
        $this->writeJson(self::SLEEP_FILE, $state);

        $senderLine = htmlspecialchars($senderName, ENT_QUOTES);
        if ($senderUsername !== '') {
            $senderLine .= ' (@' . htmlspecialchars($senderUsername, ENT_QUOTES) . ')';
        }
        $senderLine .= " | <code>{$senderId}</code>";

        $chatLine = 'پیوی';
        $linkLine = '';
        if (!$isPv) {
            $chatTitle = (string)$message->chatId;
            try {
                $cInfo = $this->getInfo($message->chatId);
                $chatTitle = $cInfo['Chat']['title'] ?? $chatTitle;
            } catch (\Throwable $e) {
                // ignore
            }
            $chatLine = htmlspecialchars($chatTitle, ENT_QUOTES) . " (<code>{$message->chatId}</code>)";
            if ($message->chatId < -1000000000000) {
                $cid = substr((string)$message->chatId, 4);
                $linkLine = "\n<b>لینک پیام:</b> https://t.me/c/{$cid}/{$message->id}";
            }
        }

        $bodyText = $text !== ''
            ? htmlspecialchars(mb_substr($text, 0, 1000, 'UTF-8'), ENT_QUOTES)
            : '[مدیا / ویس / استیکر]';

        $card = "<b>[گزارش زمان خواب]</b>\n" .
            "--------------------------------\n" .
            "<b>نوع:</b> {$triggerType}\n" .
            "<b>فرستنده:</b> {$senderLine}\n" .
            "<b>چت:</b> {$chatLine}{$linkLine}\n" .
            "<b>زمان:</b> " . date('H:i:s') . "\n" .
            "<b>متن پیام:</b>\n{$bodyText}";

        try {
            $this->messages->sendMessage([
                'peer'       => $selfId,
                'message'    => $card,
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable $e) {
            $this->logger('Sleep SavedMessages forward error: ' . $e->getMessage(), Logger::WARNING);
        }
    }

    // ==========================================================
    // Currency & Crypto Price System (.arz / .price / قیمت)
    // ==========================================================
    private function normalizeDigits(string $text): string
    {
        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $english = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        return str_replace($persian, $english, $text);
    }

    /**
     * Persian text often arrives with invisible bidi marks or Arabic keyboard letters
     * (ي/ك instead of ی/ک) — without this, «قیمت» never matches a command.
     */
    private function normalizeCommandText(string $text): string
    {
        $text = preg_replace(
            '/[\x{200B}\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u',
            '',
            $text
        ) ?? $text;

        return strtr($text, [
            'ي' => 'ی',   // Arabic yeh → Persian yeh
            'ى' => 'ی',
            'ك' => 'ک',   // Arabic kaf → Persian kaf
            'ۀ' => 'ه',
        ]);
    }

    private function formatUsd(float $val): string
    {
        if ($val >= 1000) return '$' . number_format($val, 2);
        if ($val >= 1) return '$' . number_format($val, 3);
        if ($val >= 0.01) return '$' . number_format($val, 4);
        return '$' . rtrim(rtrim(number_format($val, 8), '0'), '.');
    }

    private function formatToman(float $val): string
    {
        if ($val >= 100) return number_format(round($val)) . ' تومان';
        return rtrim(rtrim(number_format($val, 2), '0'), '.') . ' تومان';
    }

    private function formatCompactUsd(float $val): string
    {
        if ($val >= 1e12) return '$' . number_format($val / 1e12, 2) . 'T';
        if ($val >= 1e9) return '$' . number_format($val / 1e9, 2) . 'B';
        if ($val >= 1e6) return '$' . number_format($val / 1e6, 2) . 'M';
        if ($val >= 1e3) return '$' . number_format($val / 1e3, 2) . 'K';
        return '$' . number_format($val, 2);
    }

    private function formatPct(?float $pct): string
    {
        if ($pct === null) return '-';
        $sign = $pct > 0 ? '+' : '';
        return $sign . number_format($pct, 2) . '%';
    }

    private const URL_NOBITEX = 'https://apiv2.nobitex.ir/v3/orderbook/USDTIRT';
    private const URL_WALLEX  = 'https://api.wallex.ir/v1/markets';
    private const URL_FIAT    = 'https://open.er-api.com/v6/latest/USD';
    private const PRICE_STALE_MAX = 1800; // serve cached data up to 30 min when every source is down
    private const PRICE_LINE      = '--------------------------------';
    private const PRICE_TTL       = 10;   // seconds a price message stays before it is auto-deleted

    /** Runs the attempts in order; returns the first success, otherwise throws with ALL reasons. */
    private function firstSuccess(array $attempts): mixed
    {
        $errors = [];
        foreach ($attempts as [$label, $fn]) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                $errors[] = $label . ': ' . mb_substr($e->getMessage(), 0, 120, 'UTF-8');
            }
        }
        throw new \RuntimeException(implode(' | ', $errors));
    }

    // ---- individual sources (shared by the real lookups and .pricetest) ----

    private function fetchNobitexUsdt(bool $proxy): array
    {
        $json = json_decode($this->httpGet(self::URL_NOBITEX, [], $proxy, 10), true);
        if (!is_array($json) || ($json['status'] ?? '') !== 'ok') {
            throw new \RuntimeException('پاسخ نامعتبر از نوبیتکس');
        }
        $last = ((float)($json['lastTradePrice'] ?? 0)) / 10;      // rial → toman
        if ($last <= 0) throw new \RuntimeException('قیمت نوبیتکس صفر/نامعتبر');
        $bid = isset($json['bids'][0][0]) ? ((float)$json['bids'][0][0]) / 10 : $last;
        $ask = isset($json['asks'][0][0]) ? ((float)$json['asks'][0][0]) / 10 : $last;
        return ['last' => $last, 'bid' => $bid, 'ask' => $ask, 'source' => 'نوبیتکس'];
    }

    private function fetchWallexUsdt(bool $proxy): array
    {
        $json  = json_decode($this->httpGet(self::URL_WALLEX, [], $proxy, 10), true);
        $stats = $json['result']['symbols']['USDTTMN']['stats'] ?? null;
        if (!is_array($stats)) throw new \RuntimeException('پاسخ نامعتبر از والکس');
        $last = (float)($stats['lastPrice'] ?? 0);                 // already toman
        if ($last <= 0) throw new \RuntimeException('قیمت والکس صفر/نامعتبر');
        $bid = (float)($stats['bidPrice'] ?? 0) ?: $last;
        $ask = (float)($stats['askPrice'] ?? 0) ?: $last;
        return ['last' => $last, 'bid' => $bid, 'ask' => $ask, 'source' => 'والکس'];
    }

    private function fetchFiatRates(bool $proxy): array
    {
        $json = json_decode($this->httpGet(self::URL_FIAT, [], $proxy, 12), true);
        if (!is_array($json) || empty($json['rates']) || !is_array($json['rates'])) {
            throw new \RuntimeException('پاسخ نامعتبر از open.er-api');
        }
        return $json['rates'];
    }

    private function fetchCoinGecko(array $ids, bool $proxy): array
    {
        $url = 'https://api.coingecko.com/api/v3/coins/markets?vs_currency=usd&ids=' .
            urlencode(implode(',', $ids)) . '&sparkline=false&price_change_percentage=24h,7d';
        $json = json_decode($this->httpGet($url, ['User-Agent: SelfBot/1.0'], $proxy, 12), true);
        // an error object / empty list is NOT a valid result (CoinGecko answers 200 with {"status":…} sometimes)
        if (!is_array($json) || $json === [] || !array_is_list($json)) {
            throw new \RuntimeException('پاسخ نامعتبر از CoinGecko');
        }
        return $json;
    }

    // ---- cached lookups with fallbacks ----

    /**
     * The SOCKS proxy is optional. Probing it with fsockopen() would raise a PHP warning, and
     * MadelineProto turns every warning into an exception — so the probe is a real (cancellable)
     * SOCKS handshake that can never take longer than one second.
     */
    private function proxyAvailable(): bool
    {
        global $config;
        $now = time();

        if ($this->proxyState['alive'] !== null && ($now - (int)$this->proxyState['at']) < 60) {
            return (bool)$this->proxyState['alive'];
        }

        $host = (string)($config['proxy_host'] ?? '127.0.0.1');
        $port = (int)($config['proxy_port'] ?? 10808);

        $alive = false;
        try {
            $socket = (new Socks5SocketConnector("{$host}:{$port}"))
                ->connect('api.coingecko.com:443', null, new \Amp\TimeoutCancellation(0.9));
            $socket->close();
            $alive = true;
        } catch (\Throwable $e) {
            $alive = false;
        }

        $this->proxyState = ['alive' => $alive, 'at' => $now];
        return $alive;
    }

    /**
     * Direct routes first; the proxy is only tried when direct fails and the proxy is really up.
     *
     * @param array<int, array{0:string, 1:callable}> $direct
     * @param array<int, array{0:string, 1:callable}> $proxied
     */
    private function firstSuccessWithProxyFallback(array $direct, array $proxied): mixed
    {
        try {
            return $this->firstSuccess($direct);
        } catch (\Throwable $directError) {
            if (!$this->proxyAvailable()) throw $directError;

            try {
                return $this->firstSuccess($proxied);
            } catch (\Throwable $proxyError) {
                throw new \RuntimeException($directError->getMessage() . ' | ' . $proxyError->getMessage());
            }
        }
    }

    /** Returns cached data (fresh), or null. $stale=true also accepts old entries. */
    private function priceCacheGet(string $key, int $ttl, bool $stale = false): ?array
    {
        $c = $this->priceCache[$key] ?? null;
        if ($c === null) return null;
        $age = time() - $c['time'];
        if ($age < $ttl) return $c['data'];
        if ($stale && $age <= self::PRICE_STALE_MAX) return $c['data'];
        return null;
    }

    private function getUsdtTomanData(): array
    {
        if (($c = $this->priceCacheGet('usdt', 30)) !== null) return $c;

        try {
            // Wallex answers fastest; Nobitex blocks many IPs. Proxy only as a last resort.
            $data = $this->firstSuccessWithProxyFallback(
                [
                    ['والکس', fn() => $this->fetchWallexUsdt(false)],
                    ['نوبیتکس', fn() => $this->fetchNobitexUsdt(false)],
                ],
                [
                    ['والکس (پروکسی)', fn() => $this->fetchWallexUsdt(true)],
                    ['نوبیتکس (پروکسی)', fn() => $this->fetchNobitexUsdt(true)],
                ]
            );
        } catch (\Throwable $e) {
            if (($c = $this->priceCacheGet('usdt', 30, true)) !== null) {
                return $c + ['stale' => true];
            }
            throw new \RuntimeException('نرخ تتر دریافت نشد → ' . $e->getMessage());
        }

        $this->priceCache['usdt'] = ['time' => time(), 'data' => $data];
        return $data;
    }

    private function getFiatRates(): array
    {
        if (($c = $this->priceCacheGet('fiat', 300)) !== null) return $c;

        try {
            $rates = $this->firstSuccessWithProxyFallback(
                [['open.er-api', fn() => $this->fetchFiatRates(false)]],
                [['open.er-api (پروکسی)', fn() => $this->fetchFiatRates(true)]]
            );
        } catch (\Throwable $e) {
            if (($c = $this->priceCacheGet('fiat', 300, true)) !== null) return $c;
            throw new \RuntimeException('نرخ ارزهای جهانی دریافت نشد → ' . $e->getMessage());
        }

        $this->priceCache['fiat'] = ['time' => time(), 'data' => $rates];
        return $rates;
    }

    private function getCryptoMarketsByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $cacheKey = 'cg_' . md5(implode(',', $ids));
        if (($c = $this->priceCacheGet($cacheKey, 30)) !== null) return $c;

        try {
            $rows = $this->firstSuccessWithProxyFallback(
                [['CoinGecko', fn() => $this->fetchCoinGecko($ids, false)]],
                [['CoinGecko (پروکسی)', fn() => $this->fetchCoinGecko($ids, true)]]
            );
        } catch (\Throwable $e) {
            if (($c = $this->priceCacheGet($cacheKey, 30, true)) !== null) return $c;
            throw new \RuntimeException('قیمت رمزارز دریافت نشد → ' . $e->getMessage());
        }

        $this->priceCache[$cacheKey] = ['time' => time(), 'data' => $rows];
        return $rows;
    }

    /** Owner-only diagnostic: tests every price route separately and reports the exact failure. */
    private function handlePriceTest(Message $message): void
    {
        $this->replyBold($message, 'در حال تست منابع قیمت...');

        $line   = self::PRICE_LINE;
        $proxy  = $this->proxyAvailable();
        $tests  = [
            ['والکس (مستقیم)', fn() => $this->fetchWallexUsdt(false)],
            ['نوبیتکس (مستقیم)', fn() => $this->fetchNobitexUsdt(false)],
            ['نرخ ارز جهانی (مستقیم)', fn() => $this->fetchFiatRates(false)],
            ['CoinGecko (مستقیم)', fn() => $this->fetchCoinGecko(['bitcoin'], false)],
        ];
        if ($proxy) {
            $tests[] = ['والکس (پروکسی)', fn() => $this->fetchWallexUsdt(true)];
            $tests[] = ['CoinGecko (پروکسی)', fn() => $this->fetchCoinGecko(['bitcoin'], true)];
        }

        $out = "<b>نتیجه تست منابع قیمت</b>\n{$line}\n";
        foreach ($tests as [$label, $fn]) {
            $t0 = microtime(true);
            try {
                $fn();
                $out .= $label . ': <b>سالم</b> (' . round((microtime(true) - $t0) * 1000) . "ms)\n";
            } catch (\Throwable $e) {
                $out .= $label . ': <b>خطا</b> - ' . $this->scamEsc(mb_substr($e->getMessage(), 0, 120, 'UTF-8')) . "\n";
            }
        }

        global $config;
        $host = (string)($config['proxy_host'] ?? '127.0.0.1');
        $port = (int)($config['proxy_port'] ?? 10808);
        $out .= "{$line}\n";
        $out .= 'پروکسی <code>' . $this->scamEsc("socks5://{$host}:{$port}") . '</code>: ' . ($proxy ? 'در دسترس' : 'خاموش') . "\n";
        if (!$proxy) {
            $out .= "پروکسی خاموش است؛ فقط منابع مستقیم استفاده می‌شوند (مشکلی ایجاد نمی‌کند).";
        }

        $this->sendHtmlReply($message, $out);
    }

    private function searchCoinGeckoId(string $query): ?string
    {
        $url = 'https://api.coingecko.com/api/v3/search?query=' . urlencode($query);

        $parse = function (string $body): ?string {
            $json = json_decode($body, true);
            $id   = $json['coins'][0]['id'] ?? null;
            return is_string($id) && $id !== '' ? $id : null;
        };

        try {
            $id = $parse($this->httpGet($url, ['User-Agent: SelfBot/1.0'], false, 8));
            if ($id !== null) return $id;
        } catch (\Throwable $e) {
            // fall through to the proxy route
        }

        if (!$this->proxyAvailable()) return null;

        try {
            return $parse($this->httpGet($url, ['User-Agent: SelfBot/1.0'], true, 8));
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getFiatAliases(): array
    {
        return [
            'usd' => ['USD', 'دلار آمریکا'], 'دلار' => ['USD', 'دلار آمریکا'], 'dollar' => ['USD', 'دلار آمریکا'],
            'eur' => ['EUR', 'یورو'], 'یورو' => ['EUR', 'یورو'], 'euro' => ['EUR', 'یورو'],
            'gbp' => ['GBP', 'پوند انگلیس'], 'پوند' => ['GBP', 'پوند انگلیس'], 'pound' => ['GBP', 'پوند انگلیس'],
            'aed' => ['AED', 'درهم امارات'], 'درهم' => ['AED', 'درهم امارات'],
            'try' => ['TRY', 'لیر ترکیه'], 'لیر' => ['TRY', 'لیر ترکیه'],
            'cad' => ['CAD', 'دلار کانادا'], 'کانادا' => ['CAD', 'دلار کانادا'], 'دلار کانادا' => ['CAD', 'دلار کانادا'],
            'aud' => ['AUD', 'دلار استرالیا'], 'استرالیا' => ['AUD', 'دلار استرالیا'],
            'chf' => ['CHF', 'فرانک سوئیس'], 'فرانک' => ['CHF', 'فرانک سوئیس'],
            'cny' => ['CNY', 'یوان چین'], 'یوان' => ['CNY', 'یوان چین'],
            'rub' => ['RUB', 'روبل روسیه'], 'روبل' => ['RUB', 'روبل روسیه'],
            'sar' => ['SAR', 'ریال عربستان'], 'iqd' => ['IQD', 'دینار عراق'], 'دینار' => ['IQD', 'دینار عراق'],
            'afn' => ['AFN', 'افغانی'], 'افغانی' => ['AFN', 'افغانی'],
        ];
    }

    private function getCryptoAliases(): array
    {
        return [
            'btc' => 'bitcoin', 'بیت' => 'bitcoin', 'بیتکوین' => 'bitcoin', 'بیت کوین' => 'bitcoin',
            'eth' => 'ethereum', 'اتریوم' => 'ethereum', 'اتر' => 'ethereum',
            'ton' => 'the-open-network', 'تون' => 'the-open-network', 'تون کوین' => 'the-open-network',
            'تن' => 'the-open-network',
            'trx' => 'tron', 'ترون' => 'tron',
            'sol' => 'solana', 'سولانا' => 'solana', 'سول' => 'solana',
            'not' => 'notcoin', 'نات' => 'notcoin', 'نات کوین' => 'notcoin',
            'doge' => 'dogecoin', 'دوج' => 'dogecoin', 'دوج کوین' => 'dogecoin',
            'bnb' => 'binancecoin', 'بایننس' => 'binancecoin',
            'xrp' => 'ripple', 'ریپل' => 'ripple',
            'ltc' => 'litecoin', 'لایت' => 'litecoin', 'لایت کوین' => 'litecoin',
            'ada' => 'cardano', 'کاردانو' => 'cardano',
            'avax' => 'avalanche-2', 'آواکس' => 'avalanche-2',
            'shib' => 'shiba-inu', 'شیبا' => 'shiba-inu',
            'pepe' => 'pepe', 'پپه' => 'pepe',
            'dogs' => 'dogs-2', 'داگز' => 'dogs-2',
            'hmstr' => 'hamster-kombat', 'همستر' => 'hamster-kombat',
            'major' => 'major', 'میجر' => 'major',
            'cati' => 'catizen', 'کتی' => 'catizen',
            'link' => 'chainlink', 'چین لینک' => 'chainlink',
            'matic' => 'matic-network', 'pol' => 'polygon-ecosystem-token', 'پالیگان' => 'polygon-ecosystem-token',
        ];
    }

    private function isKnownCurrencyName(string $name): bool
    {
        $qLower = mb_strtolower(trim($name), 'UTF-8');
        if (in_array($qLower, ['usdt', 'tether', 'تتر', 'دلار آزاد'], true)) return true;
        return isset($this->getFiatAliases()[$qLower]) || isset($this->getCryptoAliases()[$qLower]);
    }

    private function isKnownCurrencyOrAmount(string $arg): bool
    {
        return $this->isKnownCurrencyName($arg) || $this->isQuickPriceQuery($arg);
    }

    private function isQuickPriceQuery(string $text): bool
    {
        $clean = trim($this->normalizeDigits($text));
        $currency = null;
        // «1 تون» / «1تون» / «۱۰ Ton»
        if (preg_match('/^\d+(?:[.,]\d+)?\s*([\p{L}\p{N} _-]{1,25})$/u', $clean, $m)) {
            $currency = trim($m[1]);
        } elseif (preg_match('/^([\p{L}\p{N} _-]{1,25})\s+\d+(?:[.,]\d+)?$/u', $clean, $m)) {
            $currency = trim($m[1]);
        }
        if ($currency === null || $currency === '') return false;

        $qLower = mb_strtolower($currency, 'UTF-8');
        if (in_array($qLower, ['usdt', 'tether', 'تتر'], true)) return true;
        return isset($this->getFiatAliases()[$qLower]) || isset($this->getCryptoAliases()[$qLower]);
    }

    private function formatAmount(float $val): string
    {
        $out = rtrim(rtrim(number_format($val, 4, '.', ''), '0'), '.');
        return $out === '' ? '0' : $out;
    }

    private function priceFooter(bool $stale = false): string
    {
        $out  = '';
        if ($stale) $out .= "\nمنبع قیمت پاسخ نداد؛ آخرین نرخ ذخیره‌شده نمایش داده شد.\n";
        $out .= "\n" . self::PRICE_LINE . "\n";
        $out .= "دستورها: <code>قیمت</code> | <code>قیمت تتر</code> | <code>قیمت 50 تون</code>\n";
        $out .= "حذف خودکار پس از " . self::PRICE_TTL . " ثانیه";
        return $out;
    }

    /** Dashboard: the three blocks are fetched concurrently, so a slow source cannot delay the rest. */
    private function priceOverview(Message $message): void
    {
        $line   = self::PRICE_LINE;
        $topIds = ['bitcoin', 'ethereum', 'the-open-network', 'tron', 'solana', 'binancecoin', 'dogecoin', 'notcoin'];

        $usdtFuture = \Amp\async(function (): ?array {
            try {
                return $this->getUsdtTomanData();
            } catch (\Throwable $e) {
                $this->logger('Price overview USDT: ' . $e->getMessage(), Logger::WARNING);
                return null;
            }
        });

        $fiatFuture = \Amp\async(function (): ?array {
            try {
                return $this->getFiatRates();
            } catch (\Throwable $e) {
                $this->logger('Price overview fiat: ' . $e->getMessage(), Logger::WARNING);
                return null;
            }
        });

        $cryptoFuture = \Amp\async(function () use ($topIds): array {
            try {
                return $this->getCryptoMarketsByIds($topIds);
            } catch (\Throwable $e) {
                $this->logger('Price overview crypto: ' . $e->getMessage(), Logger::WARNING);
                return [];
            }
        });

        $usdt      = $usdtFuture->await();
        $fiatRates = $fiatFuture->await();
        $coins     = $cryptoFuture->await();

        $usdtToman = $usdt !== null ? (float)$usdt['last'] : null;

        $out  = "<b>نرخ لحظه‌ای بازار</b>\n{$line}\n";
        $out .= '<b>دلار / تتر آزاد</b>';
        if ($usdt !== null) {
            $out .= ' — ' . htmlspecialchars((string)$usdt['source'], ENT_QUOTES) . "\n";
            $out .= 'آخرین معامله: <b>' . $this->formatToman((float)$usdt['last']) . "</b>\n";
            $out .= 'خرید: ' . $this->formatToman((float)$usdt['bid']) . ' | فروش: ' . $this->formatToman((float)$usdt['ask']) . "\n";
        } else {
            $out .= "\nنرخ تتر در دسترس نیست.\n";
        }

        $fiatRows = [];
        if (is_array($fiatRates)) {
            $fiatList = [
                'USD' => 'دلار آمریکا',
                'EUR' => 'یورو',
                'GBP' => 'پوند انگلیس',
                'AED' => 'درهم امارات',
                'TRY' => 'لیر ترکیه',
                'CAD' => 'دلار کانادا',
            ];
            foreach ($fiatList as $code => $faName) {
                $rate = (float)($fiatRates[$code] ?? 0);
                if ($rate <= 0) continue;

                $row = "{$faName} ({$code}): ";
                $row .= $usdtToman !== null
                    ? '<b>' . $this->formatToman((1 / $rate) * $usdtToman) . '</b>'
                    : $this->formatUsd(1 / $rate);
                $fiatRows[] = $row;
            }
        }

        if ($fiatRows !== []) {
            $out .= "{$line}\n<b>ارزهای رایج</b>" . ($usdtToman !== null ? ' (بر پایه تتر)' : '') . "\n";
            $out .= implode("\n", $fiatRows) . "\n";
        }

        $coinRows = [];
        foreach ($coins as $coin) {
            $sym      = strtoupper((string)($coin['symbol'] ?? ''));
            $priceUsd = (float)($coin['current_price'] ?? 0);
            if ($sym === '' || $priceUsd <= 0) continue;

            $pct  = $this->formatPct(isset($coin['price_change_percentage_24h_in_currency']) ? (float)$coin['price_change_percentage_24h_in_currency'] : null);
            $row  = "<code>{$sym}</code>: <b>" . $this->formatUsd($priceUsd) . '</b>';
            if ($usdtToman !== null) $row .= ' | ' . $this->formatToman($priceUsd * $usdtToman);
            $row .= " ({$pct})";
            $coinRows[] = $row;
        }

        if ($coinRows !== []) {
            $out .= "{$line}\n<b>رمزارزهای محبوب</b>\n";
            $out .= implode("\n", $coinRows) . "\n";
        }

        if ($usdtToman === null && $fiatRows === [] && $coinRows === []) {
            $this->replyBold(
                $message,
                "هیچ منبع قیمتی پاسخ نداد.\nاتصال پروکسی و اینترنت را بررسی کنید.\nعیب‌یابی: .pricetest"
            );
            return;
        }

        $out .= $this->priceFooter($usdt !== null && !empty($usdt['stale']));
        $this->sendAutoDeleteHtmlReply($message, $out, self::PRICE_TTL);
    }

    private function isPriceSystemEnabled(): bool
    {
        $cfg = $this->readJson(self::PRICE_CONFIG_FILE);
        return isset($cfg['enabled']) ? (bool)$cfg['enabled'] : true;
    }

    private function setPriceSystemEnabled(bool $enabled): void
    {
        $this->writeJson(self::PRICE_CONFIG_FILE, ['enabled' => $enabled]);
    }

    private function handlePriceCommand(Message $message, string $args): void
    {
        $clean  = trim($this->normalizeDigits($args));
        $amount = null;
        $query  = $clean;

        if (preg_match('/^(\d+(?:[.,]\d+)?)\s+(.+)$/u', $clean, $m)) {
            $amount = (float)str_replace(',', '', $m[1]);
            $query  = trim($m[2]);
        } elseif (preg_match('/^(.+?)\s+(\d+(?:[.,]\d+)?)$/u', $clean, $m)) {
            $query  = trim($m[1]);
            $amount = (float)str_replace(',', '', $m[2]);
        }

        try {
            if ($query === '') {
                $this->priceOverview($message);
                return;
            }

            $qLower = mb_strtolower($query, 'UTF-8');
            $line   = self::PRICE_LINE;

            // ---------- 1. Tether ----------
            if (in_array($qLower, ['usdt', 'tether', 'تتر', 'دلار آزاد'], true)) {
                $usdt = $this->getUsdtTomanData();
                $qty  = $amount ?? 1.0;

                $out  = "<b>قیمت تتر (USDT)</b>\n{$line}\n";
                $out .= 'منبع: ' . htmlspecialchars((string)$usdt['source'], ENT_QUOTES) . "\n";
                $out .= 'آخرین معامله: <b>' . $this->formatToman((float)$usdt['last']) . "</b>\n";
                $out .= 'خرید (Bid): ' . $this->formatToman((float)$usdt['bid']) . "\n";
                $out .= 'فروش (Ask): ' . $this->formatToman((float)$usdt['ask']) . "\n";
                $out .= "قیمت جهانی: \$1.00\n";

                if ($amount !== null) {
                    $out .= "{$line}\n<b>محاسبه {$this->formatAmount($qty)} تتر</b>\n";
                    $out .= 'معادل دلاری: <b>$' . number_format($qty, 2) . "</b>\n";
                    $out .= 'معادل تومانی: <b>' . $this->formatToman($qty * (float)$usdt['last']) . "</b>\n";
                }

                $this->sendAutoDeleteHtmlReply($message, $out . $this->priceFooter(!empty($usdt['stale'])), self::PRICE_TTL);
                return;
            }

            // ---------- 2. Fiat ----------
            $fiatAliases = $this->getFiatAliases();
            if (isset($fiatAliases[$qLower])) {
                [$code, $faName] = $fiatAliases[$qLower];

                $usdtFuture = \Amp\async(function (): array {
                    return $this->getUsdtTomanData();
                });
                $fiatFuture = \Amp\async(function (): array {
                    return $this->getFiatRates();
                });

                $usdt      = $usdtFuture->await();
                $fiatRates = $fiatFuture->await();
                $rate      = (float)($fiatRates[$code] ?? 0);
                if ($rate <= 0) {
                    $this->replyBold($message, "نرخ {$faName} در دسترس نیست.");
                    return;
                }

                $unitUsd   = 1 / $rate;
                $unitToman = $unitUsd * (float)$usdt['last'];

                $out  = "<b>قیمت {$faName} ({$code})</b>\n{$line}\n";
                $out .= 'قیمت واحد: <b>' . $this->formatToman($unitToman) . "</b>\n";
                if ($code !== 'USD') {
                    $out .= 'برابری: 1 ' . $code . ' = ' . $this->formatAmount($unitUsd) . ' USD | 1 USD = ' . $this->formatAmount($rate) . " {$code}\n";
                }

                if ($amount !== null) {
                    $out .= "{$line}\n<b>محاسبه {$this->formatAmount($amount)} {$code}</b>\n";
                    $out .= 'به تومان: <b>' . $this->formatToman($amount * $unitToman) . "</b>\n";
                    $out .= 'به دلار: <b>' . $this->formatUsd($amount * $unitUsd) . "</b>\n";
                } else {
                    $out .= "{$line}\n<b>تبدیل سریع</b>\n";
                    foreach ([10, 50, 100] as $n) {
                        $out .= "{$n} {$code}: " . $this->formatToman($n * $unitToman) . "\n";
                    }
                }

                $this->sendAutoDeleteHtmlReply($message, $out . $this->priceFooter(!empty($usdt['stale'])), self::PRICE_TTL);
                return;
            }

            // ---------- 3. Crypto ----------
            $cryptoAliases = $this->getCryptoAliases();
            $coinId = $cryptoAliases[$qLower] ?? $this->searchCoinGeckoId($query);

            if ($coinId === null) {
                // Ignore unknown words after «قیمت»; these are often ordinary conversation.
                return;
            }

            $marketsFuture = \Amp\async(function () use ($coinId): array {
                return $this->getCryptoMarketsByIds([$coinId]);
            });
            $usdtFuture = \Amp\async(function (): ?array {
                try {
                    return $this->getUsdtTomanData();
                } catch (\Throwable $e) {
                    $this->logger('Price crypto USDT: ' . $e->getMessage(), Logger::WARNING);
                    return null;
                }
            });

            $markets = $marketsFuture->await();
            $coin    = $markets[0] ?? null;
            if ($coin === null) {
                $this->replyBold($message, 'اطلاعات این ارز در حال حاضر در دسترس نیست.');
                return;
            }

            $usdt = $usdtFuture->await();
            $usdtToman = $usdt !== null ? (float)$usdt['last'] : null;

            $name     = htmlspecialchars((string)($coin['name'] ?? $coinId), ENT_QUOTES);
            $sym      = strtoupper((string)($coin['symbol'] ?? ''));
            $rank     = isset($coin['market_cap_rank']) ? (int)$coin['market_cap_rank'] : 0;
            $priceUsd = (float)($coin['current_price'] ?? 0);
            $pct24    = $this->formatPct(isset($coin['price_change_percentage_24h_in_currency']) ? (float)$coin['price_change_percentage_24h_in_currency'] : null);
            $pct7d    = $this->formatPct(isset($coin['price_change_percentage_7d_in_currency']) ? (float)$coin['price_change_percentage_7d_in_currency'] : null);
            $high24   = isset($coin['high_24h']) ? $this->formatUsd((float)$coin['high_24h']) : '-';
            $low24    = isset($coin['low_24h']) ? $this->formatUsd((float)$coin['low_24h']) : '-';
            $vol24    = isset($coin['total_volume']) ? $this->formatCompactUsd((float)$coin['total_volume']) : '-';
            $mcap     = isset($coin['market_cap']) ? $this->formatCompactUsd((float)$coin['market_cap']) : '-';
            $ath      = isset($coin['ath']) ? $this->formatUsd((float)$coin['ath']) : '-';
            $athPct   = $this->formatPct(isset($coin['ath_change_percentage']) ? (float)$coin['ath_change_percentage'] : null);
            $supply   = isset($coin['circulating_supply']) ? number_format((float)$coin['circulating_supply']) . " {$sym}" : '-';

            $out  = "<b>{$name} ({$sym})</b>\n{$line}\n";
            if ($rank > 0) $out .= "رتبه بازار: #{$rank}\n";
            $out .= 'قیمت دلاری: <b>' . $this->formatUsd($priceUsd) . "</b>\n";
            if ($usdtToman !== null) {
                $out .= 'قیمت تومانی: <b>' . $this->formatToman($priceUsd * $usdtToman) . "</b>\n";
            }

            if ($amount !== null) {
                $out .= "{$line}\n<b>محاسبه {$this->formatAmount($amount)} {$sym}</b>\n";
                $out .= 'به دلار: <b>' . $this->formatUsd($amount * $priceUsd) . "</b>\n";
                if ($usdtToman !== null) {
                    $out .= 'به تومان: <b>' . $this->formatToman($amount * $priceUsd * $usdtToman) . "</b>\n";
                }
            }

            $out .= "{$line}\n<b>جزئیات بازار</b>\n";
            $out .= "تغییر ۲۴ ساعته: {$pct24} | ۷ روزه: {$pct7d}\n";
            $out .= "کف و سقف ۲۴ ساعته: {$low24} تا {$high24}\n";
            $out .= "حجم معاملات ۲۴ ساعته: {$vol24}\n";
            $out .= "ارزش بازار (Market Cap): {$mcap}\n";
            $out .= "سقف تاریخی (ATH): {$ath} ({$athPct})\n";
            $out .= "عرضه در گردش: {$supply}";

            $this->sendAutoDeleteHtmlReply($message, $out . $this->priceFooter($usdt !== null && !empty($usdt['stale'])), self::PRICE_TTL);
        } catch (\Throwable $e) {
            $this->logger('Price error: ' . $e->getMessage(), Logger::WARNING);
            $this->replyBold(
                $message,
                'خطا در دریافت قیمت: ' . mb_substr($e->getMessage(), 0, 300, 'UTF-8') . "\n(برای عیب‌یابی: .pricetest)"
            );
        }
    }

    // ==========================================================
    // Typing
    // ==========================================================
    private function startTyping(int $chatId): void
    {
        if (!$this->autoTypingEnabled) return;
        if (in_array($chatId, self::TYPING_BLOCKED_CHATS, true)) return;

        $actions = [
            'sendMessageTypingAction',
            'sendMessageRecordVideoAction',
            'sendMessageUploadVideoAction',
            'sendMessageRecordAudioAction',
            'sendMessageUploadAudioAction',
            'sendMessageUploadPhotoAction',
            'sendMessageUploadDocumentAction',
            'sendMessageGeoLocationAction',
            'sendMessageChooseContactAction',
            'sendMessageRecordRoundAction',
            'sendMessageUploadRoundAction',
        ];

        // one loop per chat — otherwise every incoming message would start another 5-minute loop
        if (($this->typingActive[$chatId] ?? 0) > time()) return;
        $this->typingActive[$chatId] = time() + 300;

        \Amp\async(function () use ($chatId, $actions) {
            $startTime = time();
            $duration  = 300;

            while (time() - $startTime < $duration) {
                try {
                    $randomAction = $actions[array_rand($actions)];
                    $this->messages->setTyping([
                        'peer' => $chatId,
                        'action' => ['_' => $randomAction],
                    ]);
                } catch (FloodWaitError $e) {
                    break;
                } catch (\Throwable $e) {
                    break;
                }
                \Amp\delay(4);
            }
            unset($this->typingActive[$chatId]);
        });
    }
}

SelfBotHandler::startAndLoop('session.madeline', $settings);