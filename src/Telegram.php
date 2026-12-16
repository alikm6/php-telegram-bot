<?php

declare(strict_types=1);

namespace TelegramBot;

use Closure;
use Curl\Curl;
use Curl\MultiCurl;
use CURLFile;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;
use TelegramBot\Exception\TelegramApiException;
use TelegramBot\Exception\TelegramBatchException;
use TelegramBot\Exception\TelegramException;
use TelegramBot\Exception\TelegramSecurityException;
use TelegramBot\Exception\TelegramTransportException;

/**
 * Class representing a Telegram Bot API client.
 *
 * Class Version: 2.1.0
 * Telegram API Version: 10.5
 *
 * @package TelegramBot
 */
class Telegram
{
    /**
     * Official Telegram webhook IP ranges.
     *
     * @see https://core.telegram.org/bots/webhooks#the-short-version
     */
    public const array TELEGRAM_WEBHOOK_CIDRS = [
        '149.154.160.0/20',
        '91.108.4.0/22',
    ];

    /**
     * All official Telegram server, DC, link-preview crawler, and media-fetcher IPv4/IPv6 ranges.
     *
     * @see https://core.telegram.org/resources/cidr.txt
     */
    public const array TELEGRAM_CIDRS = [
        '91.108.4.0/22',
        '91.108.8.0/22',
        '91.108.12.0/22',
        '91.108.16.0/22',
        '91.108.20.0/22',
        '91.108.56.0/22',
        '91.105.192.0/23',
        '149.154.160.0/20',
        '185.76.151.0/24',
        '2001:b28:f23d::/48',
        '2001:b28:f23f::/48',
        '2001:67c:4e8::/48',
        '2001:b28:f23c::/48',
        '2a0a:f280::/32',
    ];

    private int $timeout = 60;
    private int $connectTimeout = 10;

    private string $token;
    private string $apiUrl = 'https://api.telegram.org';
    private bool $testEnvironment = false;
    private ?string $proxy = null;
    private ?int $proxyPort = null;
    private ?string $proxyUsername = null;
    private ?string $proxyPassword = null;
    private ?string $lastResponse = null;
    private ?TelegramException $lastError = null;
    /** @var (Closure(TelegramException): void)|null */
    private ?Closure $errorHandler = null;
    private ?int $updateUserId = null;
    private ?int $updateChatId = null;
    private RequestOptions $defaultOptions;
    private MultiCurl $multiCurl;

    /**
     * Create a new Telegram Bot API client.
     *
     * @throws InvalidArgumentException If the bot token is empty.
     */
    public function __construct(
        #[SensitiveParameter]
        string $token,
        RequestOptions $defaultOptions = new RequestOptions(),
    ) {
        $trimmedToken = trim($token);
        if ($trimmedToken === '') {
            throw new InvalidArgumentException('Bot token cannot be empty.');
        }

        $this->token = $trimmedToken;
        $this->defaultOptions = $defaultOptions;

        $this->multiCurl = new MultiCurl();
        $this->multiCurl->setTimeout($this->timeout);
        $this->multiCurl->setConnectTimeout($this->connectTimeout);
    }

    /**
     * Set the total request timeout in seconds (applies to both MultiCurl and background requests).
     *
     * @throws InvalidArgumentException If $timeout is less than 1.
     */
    public function setTimeout(int $timeout): self
    {
        if ($timeout < 1) {
            throw new InvalidArgumentException('Timeout must be at least 1 second.');
        }

        $this->timeout = $timeout;
        $this->multiCurl->setTimeout($this->timeout);

        return $this;
    }

    /**
     * Set the connection timeout in seconds (applies to both MultiCurl and background requests).
     *
     * @throws InvalidArgumentException If $timeout is less than 1.
     */
    public function setConnectTimeout(int $timeout): self
    {
        if ($timeout < 1) {
            throw new InvalidArgumentException('Connect timeout must be at least 1 second.');
        }

        $this->connectTimeout = $timeout;
        $this->multiCurl->setConnectTimeout($this->connectTimeout);

        return $this;
    }

    /**
     * Set a custom Bot API base URL (e.g. for a self-hosted Local Bot API Server).
     *
     * @throws InvalidArgumentException If the URL is invalid or does not use http/https.
     */
    public function setApiUrl(string $apiUrl): self
    {
        $apiUrl = rtrim(trim($apiUrl), '/');

        if ($apiUrl === '' || filter_var($apiUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Invalid API URL.');
        }

        $scheme = parse_url($apiUrl, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new InvalidArgumentException('API URL must use the http or https scheme.');
        }

        $this->apiUrl = $apiUrl;

        return $this;
    }

    /**
     * Enable or disable Telegram's test environment (/bot<token>/test/<method>).
     */
    public function useTestEnvironment(bool $enabled = true): self
    {
        $this->testEnvironment = $enabled;

        return $this;
    }

    /**
     * Configure or clear an HTTP/SOCKS proxy (applies to both MultiCurl and background requests).
     *
     * Pass null or an empty string to disable the proxy.
     *
     * @throws InvalidArgumentException If $port is outside 1..65535.
     */
    public function setProxy(
        ?string $proxy,
        ?int $port = null,
        ?string $username = null,
        #[SensitiveParameter]
        ?string $password = null,
    ): self {
        if ($proxy === null || trim($proxy) === '') {
            $this->proxy = null;
            $this->proxyPort = null;
            $this->proxyUsername = null;
            $this->proxyPassword = null;

            $this->multiCurl->setOpt(CURLOPT_PROXY, '');
            $this->multiCurl->setOpt(CURLOPT_PROXYPORT, 0);
            $this->multiCurl->setOpt(CURLOPT_PROXYUSERPWD, '');

            return $this;
        }

        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new InvalidArgumentException('Proxy port must be between 1 and 65535.');
        }

        $proxy = trim($proxy);

        $this->proxy = $proxy;
        $this->proxyPort = $port;
        $this->proxyUsername = $username;
        $this->proxyPassword = $password;

        $this->multiCurl->setOpt(CURLOPT_PROXYPORT, 0);
        $this->multiCurl->setOpt(CURLOPT_PROXYUSERPWD, '');
        $this->multiCurl->setProxy($proxy, $port, $username, $password);

        if ($username !== null && $password === null) {
            $this->multiCurl->setOpt(CURLOPT_PROXYUSERPWD, $username);
        }

        return $this;
    }

    /**
     * Register (or clear with null) a callback invoked on every API or transport error.
     *
     * @param (callable(TelegramException): void)|null $handler
     */
    public function onError(?callable $handler): self
    {
        $this->errorHandler = $handler !== null ? Closure::fromCallable($handler) : null;

        return $this;
    }

    /**
     * Get the raw response string from the most recent synchronous API call.
     */
    public function getLastResponse(): ?string
    {
        return $this->lastResponse;
    }

    /**
     * Get the exception from the most recent API or batch call, or null if it succeeded.
     */
    public function getLastError(): ?TelegramException
    {
        return $this->lastError;
    }

    /**
     * Get the user ID extracted by the most recent parseUpdate() call.
     */
    public function getUpdateUserId(): ?int
    {
        return $this->updateUserId;
    }

    /**
     * Get the chat ID extracted by the most recent parseUpdate() call.
     */
    public function getUpdateChatId(): ?int
    {
        return $this->updateChatId;
    }

    /**
     * Build the full download URL for a file_path returned by getFile().
     *
     * @throws InvalidArgumentException If $filePath is empty.
     */
    public function getFileUrl(string $filePath): string
    {
        $trimmedPath = ltrim(trim($filePath), '/');
        if ($trimmedPath === '') {
            throw new InvalidArgumentException('File path cannot be empty.');
        }

        $testPrefix = $this->testEnvironment ? '/test' : '';

        return "{$this->apiUrl}/file/bot{$this->token}{$testPrefix}/{$trimmedPath}";
    }

    /**
     * Extract the numeric bot ID from the configured bot token, or null if malformed.
     */
    public function getBotId(): ?int
    {
        if (!str_contains($this->token, ':')) {
            return null;
        }

        [$botId] = explode(':', $this->token, 2);

        return preg_match('/^\d+$/', $botId) === 1 ? (int) $botId : null;
    }

    /**
     * Parse an incoming Telegram update (from $update or php://input) and extract user/chat IDs.
     *
     * @param array<string, mixed>|null $update
     *
     * @return array<string, mixed>|null
     */
    public function parseUpdate(?array $update = null): ?array
    {
        $this->updateUserId = null;
        $this->updateChatId = null;

        if ($update === null) {
            $raw = file_get_contents('php://input');
            if (!is_string($raw) || trim($raw) === '') {
                return null;
            }

            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }

            if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
                return null;
            }

            /** @var array<string, mixed> $decoded */
            $update = $decoded;
        } elseif ($update === []) {
            return null;
        }

        $updatePaths = [
            'message' => [['chat', 'id'], ['from', 'id']],
            'edited_message' => [['chat', 'id'], ['from', 'id']],
            'channel_post' => [['chat', 'id'], null],
            'edited_channel_post' => [['chat', 'id'], null],
            'business_connection' => [['user_chat_id'], ['user', 'id']],
            'business_message' => [['chat', 'id'], ['from', 'id']],
            'edited_business_message' => [['chat', 'id'], ['from', 'id']],
            'deleted_business_messages' => [['chat', 'id'], null],
            'guest_message' => [['chat', 'id'], ['from', 'id']],
            'message_reaction' => [['chat', 'id'], ['user', 'id']],
            'message_reaction_count' => [['chat', 'id'], null],
            'inline_query' => [null, ['from', 'id']],
            'chosen_inline_result' => [null, ['from', 'id']],
            'callback_query' => [['message', 'chat', 'id'], ['from', 'id']],
            'widget_query' => [['chat', 'id'], ['from', 'id']],
            'shared_widget_query' => [null, ['from', 'id']],
            'shipping_query' => [null, ['from', 'id']],
            'pre_checkout_query' => [null, ['from', 'id']],
            'purchased_paid_media' => [null, ['from', 'id']],
            'poll_answer' => [['voter_chat', 'id'], ['user', 'id']],
            'my_chat_member' => [['chat', 'id'], ['from', 'id']],
            'chat_member' => [['chat', 'id'], ['from', 'id']],
            'chat_join_request' => [['chat', 'id'], ['from', 'id']],
            'chat_boost' => [['chat', 'id'], ['boost', 'source', 'user', 'id']],
            'removed_chat_boost' => [['chat', 'id'], ['source', 'user', 'id']],
            'managed_bot' => [null, ['user', 'id']],
            'subscription' => [null, ['user', 'id']],
            'stopped_message_generation' => [['chat', 'id'], null],
        ];

        foreach ($updatePaths as $type => [$chatPath, $userPath]) {
            if (!isset($update[$type]) || !is_array($update[$type]) || $update[$type] === []) {
                continue;
            }

            if ($chatPath !== null) {
                $this->updateChatId = self::extractInt($update[$type], $chatPath);
            }
            if ($userPath !== null) {
                $this->updateUserId = self::extractInt($update[$type], $userPath);
            }

            break;
        }

        return $update;
    }

    /**
     * More information: https://core.telegram.org/bots/api#getupdates
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUpdates(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUpdates', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setwebhook
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setWebhook(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setWebhook', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletewebhook
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteWebhook(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteWebhook', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getwebhookinfo
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getWebhookInfo(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getWebhookInfo', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getme
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMe(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMe', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#logout
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function logOut(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('logOut', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#close
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function close(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('close', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#forwardmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function forwardMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('forwardMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#forwardmessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function forwardMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('forwardMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#copymessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function copyMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('copyMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#copymessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function copyMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('copyMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendphoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendPhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendPhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendlivephoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendLivePhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendLivePhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendaudio
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendAudio(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendAudio', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#senddocument
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendDocument(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendDocument', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendvideo
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendVideo(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendVideo', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendanimation
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendAnimation(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendAnimation', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendvoice
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendVoice(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendVoice', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendvideonote
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendVideoNote(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendVideoNote', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendwidget
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendWidget(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendWidget', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendsharedwidget
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendSharedWidget(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendSharedWidget', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendpaidmedia
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendPaidMedia(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendPaidMedia', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendmediagroup
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendMediaGroup(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendMediaGroup', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendlocation
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendLocation(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendLocation', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendvenue
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendVenue(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendVenue', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendcontact
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendContact(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendContact', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendpoll
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendPoll(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendPoll', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendchecklist
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendChecklist(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendChecklist', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#senddice
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendDice(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendDice', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendmessagedraft
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendMessageDraft(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendMessageDraft', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendchataction
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendChatAction(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendChatAction', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmessagereaction
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMessageReaction(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMessageReaction', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getuserprofilephotos
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUserProfilePhotos(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUserProfilePhotos', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getuserprofileaudios
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUserProfileAudios(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUserProfileAudios', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setuseremojistatus
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setUserEmojiStatus(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setUserEmojiStatus', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getfile
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getFile(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getFile', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#banchatmember
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function banChatMember(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('banChatMember', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unbanchatmember
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unbanChatMember(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unbanChatMember', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#restrictchatmember
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function restrictChatMember(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('restrictChatMember', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#promotechatmember
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function promoteChatMember(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('promoteChatMember', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatadministratorcustomtitle
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatAdministratorCustomTitle(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatAdministratorCustomTitle', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatmembertag
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatMemberTag(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatMemberTag', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#banchatsenderchat
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function banChatSenderChat(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('banChatSenderChat', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unbanchatsenderchat
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unbanChatSenderChat(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unbanChatSenderChat', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatpermissions
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatPermissions(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatPermissions', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#exportchatinvitelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function exportChatInviteLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('exportChatInviteLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#createchatinvitelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function createChatInviteLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('createChatInviteLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editchatinvitelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editChatInviteLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editChatInviteLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#createchatsubscriptioninvitelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function createChatSubscriptionInviteLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('createChatSubscriptionInviteLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editchatsubscriptioninvitelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editChatSubscriptionInviteLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editChatSubscriptionInviteLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#revokechatinvitelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function revokeChatInviteLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('revokeChatInviteLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#approvechatjoinrequest
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function approveChatJoinRequest(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('approveChatJoinRequest', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#declinechatjoinrequest
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function declineChatJoinRequest(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('declineChatJoinRequest', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answerchatjoinrequestquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerChatJoinRequestQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerChatJoinRequestQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendchatjoinrequestwebapp
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendChatJoinRequestWebApp(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendChatJoinRequestWebApp', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatphoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatPhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatPhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletechatphoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteChatPhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteChatPhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchattitle
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatTitle(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatTitle', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatdescription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatDescription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatDescription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#pinchatmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function pinChatMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('pinChatMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unpinchatmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unpinChatMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unpinChatMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unpinallchatmessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unpinAllChatMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unpinAllChatMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#leavechat
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function leaveChat(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('leaveChat', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchat
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChat(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChat', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchatadministrators
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChatAdministrators(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChatAdministrators', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchatmembercount
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChatMemberCount(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChatMemberCount', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchatmember
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChatMember(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChatMember', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchatsharethemebackdrops
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChatShareThemeBackdrops(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChatShareThemeBackdrops', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getuserpersonalchatmessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUserPersonalChatMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUserPersonalChatMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatstickerset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatStickerSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatStickerSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletechatstickerset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteChatStickerSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteChatStickerSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getforumtopiciconstickers
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getForumTopicIconStickers(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getForumTopicIconStickers', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#createforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function createForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('createForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#closeforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function closeForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('closeForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#reopenforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function reopenForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('reopenForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deleteforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unpinallforumtopicmessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unpinAllForumTopicMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unpinAllForumTopicMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editgeneralforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editGeneralForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editGeneralForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#closegeneralforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function closeGeneralForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('closeGeneralForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#reopengeneralforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function reopenGeneralForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('reopenGeneralForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#hidegeneralforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function hideGeneralForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('hideGeneralForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unhidegeneralforumtopic
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unhideGeneralForumTopic(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unhideGeneralForumTopic', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#unpinallgeneralforumtopicmessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function unpinAllGeneralForumTopicMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('unpinAllGeneralForumTopicMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answercallbackquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerCallbackQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerCallbackQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answerwidgetquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerWidgetQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerWidgetQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answerguestquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerGuestQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerGuestQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getuserchatboosts
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUserChatBoosts(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUserChatBoosts', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getbusinessconnection
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getBusinessConnection(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getBusinessConnection', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmanagedbottoken
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getManagedBotToken(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getManagedBotToken', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#replacemanagedbottoken
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function replaceManagedBotToken(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('replaceManagedBotToken', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmanagedbotaccesssettings
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getManagedBotAccessSettings(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getManagedBotAccessSettings', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmanagedbotaccesssettings
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setManagedBotAccessSettings(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setManagedBotAccessSettings', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmysettings
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMySettings(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMySettings', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmycommands
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMyCommands(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMyCommands', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletemycommands
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteMyCommands(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteMyCommands', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmycommands
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMyCommands(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMyCommands', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmyname
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMyName(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMyName', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmyname
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMyName(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMyName', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmydescription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMyDescription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMyDescription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmydescription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMyDescription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMyDescription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmyshortdescription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMyShortDescription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMyShortDescription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmyshortdescription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMyShortDescription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMyShortDescription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmyprofilephoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMyProfilePhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMyProfilePhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#removemyprofilephoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function removeMyProfilePhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('removeMyProfilePhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setchatmenubutton
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setChatMenuButton(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setChatMenuButton', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchatmenubutton
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChatMenuButton(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChatMenuButton', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setmydefaultadministratorrights
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setMyDefaultAdministratorRights(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setMyDefaultAdministratorRights', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmydefaultadministratorrights
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMyDefaultAdministratorRights(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMyDefaultAdministratorRights', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getavailablegifts
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getAvailableGifts(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getAvailableGifts', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendgift
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendGift(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendGift', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#giftpremiumsubscription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function giftPremiumSubscription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('giftPremiumSubscription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#verifyuser
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function verifyUser(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('verifyUser', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#verifychat
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function verifyChat(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('verifyChat', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#removeuserverification
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function removeUserVerification(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('removeUserVerification', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#removechatverification
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function removeChatVerification(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('removeChatVerification', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#readbusinessmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function readBusinessMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('readBusinessMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletebusinessmessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteBusinessMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteBusinessMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountname
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setBusinessAccountName(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setBusinessAccountName', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountusername
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setBusinessAccountUsername(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setBusinessAccountUsername', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountbio
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setBusinessAccountBio(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setBusinessAccountBio', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountprofilephoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setBusinessAccountProfilePhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setBusinessAccountProfilePhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#removebusinessaccountprofilephoto
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function removeBusinessAccountProfilePhoto(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('removeBusinessAccountProfilePhoto', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountgiftsettings
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setBusinessAccountGiftSettings(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setBusinessAccountGiftSettings', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getbusinessaccountstarbalance
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getBusinessAccountStarBalance(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getBusinessAccountStarBalance', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#transferbusinessaccountstars
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function transferBusinessAccountStars(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('transferBusinessAccountStars', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getbusinessaccountgifts
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getBusinessAccountGifts(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getBusinessAccountGifts', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getusergifts
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUserGifts(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUserGifts', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getchatgifts
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getChatGifts(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getChatGifts', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getuniquegift
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getUniqueGift(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getUniqueGift', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#convertgifttostars
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function convertGiftToStars(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('convertGiftToStars', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#upgradegift
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function upgradeGift(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('upgradeGift', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#transfergift
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function transferGift(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('transferGift', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletebusinessaccountgift
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteBusinessAccountGift(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteBusinessAccountGift', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#poststory
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function postStory(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('postStory', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#repoststory
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function repostStory(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('repostStory', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editstory
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editStory(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editStory', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletestory
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteStory(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteStory', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answerwebappquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerWebAppQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerWebAppQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#savepreparedinlinemessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function savePreparedInlineMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('savePreparedInlineMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#savepreparedkeyboardbutton
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function savePreparedKeyboardButton(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('savePreparedKeyboardButton', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagetext
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageText(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageText', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagecaption
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageCaption(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageCaption', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagemedia
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageMedia(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageMedia', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagelivelocation
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageLiveLocation(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageLiveLocation', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#stopmessagelivelocation
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function stopMessageLiveLocation(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('stopMessageLiveLocation', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagechecklist
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageChecklist(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageChecklist', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagewidgetdata
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageWidgetData(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageWidgetData', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editsharedwidgetdata
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editSharedWidgetData(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editSharedWidgetData', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editmessagereplymarkup
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editMessageReplyMarkup(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editMessageReplyMarkup', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#stoppoll
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function stopPoll(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('stopPoll', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagetext
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editEphemeralMessageText(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editEphemeralMessageText', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagemedia
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editEphemeralMessageMedia(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editEphemeralMessageMedia', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagecaption
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editEphemeralMessageCaption(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editEphemeralMessageCaption', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagereplymarkup
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editEphemeralMessageReplyMarkup(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editEphemeralMessageReplyMarkup', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#approvesuggestedpost
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function approveSuggestedPost(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('approveSuggestedPost', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#declinesuggestedpost
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function declineSuggestedPost(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('declineSuggestedPost', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletemessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletemessages
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteMessages(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteMessages', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deleteephemeralmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteEphemeralMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteEphemeralMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletemessagereaction
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteMessageReaction(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteMessageReaction', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deleteallmessagereactions
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteAllMessageReactions(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteAllMessageReactions', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendsticker
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendSticker(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendSticker', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getstickerset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getStickerSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getStickerSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getcustomemojistickers
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getCustomEmojiStickers(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getCustomEmojiStickers', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#uploadstickerfile
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function uploadStickerFile(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('uploadStickerFile', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#createnewstickerset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function createNewStickerSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('createNewStickerSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#addstickertoset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function addStickerToSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('addStickerToSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setstickerpositioninset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setStickerPositionInSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setStickerPositionInSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletestickerfromset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteStickerFromSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteStickerFromSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#replacestickerinset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function replaceStickerInSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('replaceStickerInSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setstickeremojilist
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setStickerEmojiList(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setStickerEmojiList', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setstickerkeywords
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setStickerKeywords(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setStickerKeywords', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setstickermaskposition
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setStickerMaskPosition(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setStickerMaskPosition', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setstickersettitle
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setStickerSetTitle(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setStickerSetTitle', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setstickersetthumbnail
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setStickerSetThumbnail(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setStickerSetThumbnail', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setcustomemojistickersetthumbnail
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setCustomEmojiStickerSetThumbnail(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setCustomEmojiStickerSetThumbnail', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#deletestickerset
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function deleteStickerSet(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('deleteStickerSet', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendrichmessage
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendRichMessage(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendRichMessage', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendrichmessagedraft
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendRichMessageDraft(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendRichMessageDraft', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answerinlinequery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerInlineQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerInlineQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendinvoice
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendInvoice(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendInvoice', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#createinvoicelink
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function createInvoiceLink(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('createInvoiceLink', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answershippingquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerShippingQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerShippingQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#answerprecheckoutquery
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function answerPreCheckoutQuery(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('answerPreCheckoutQuery', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getmystarbalance
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getMyStarBalance(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getMyStarBalance', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getstartransactions
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getStarTransactions(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getStarTransactions', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#refundstarpayment
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function refundStarPayment(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('refundStarPayment', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#edituserstarsubscription
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function editUserStarSubscription(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('editUserStarSubscription', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setpassportdataerrors
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setPassportDataErrors(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setPassportDataErrors', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#sendgame
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendGame(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('sendGame', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#setgamescore
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function setGameScore(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('setGameScore', $parameters, $options);
    }
    /**
     * More information: https://core.telegram.org/bots/api#getgamehighscores
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function getGameHighScores(array $parameters = [], ?RequestOptions $options = null): mixed
    {
        return $this->sendMethod('getGameHighScores', $parameters, $options);
    }

    /**
     * Send a single Telegram Bot API request.
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    public function sendMethod(string $method, array $parameters = [], ?RequestOptions $options = null): mixed
    {
        $this->lastError = null;
        $this->lastResponse = null;

        $effectiveOptions = $options ?? $this->defaultOptions;
        $mainUrl = $this->buildMethodUrl($method);

        try {
            $normalized = $this->normalizeParameters($method, $parameters);
        } catch (TelegramTransportException $e) {
            $this->recordError($e);

            throw $e;
        }

        if ($effectiveOptions->runInBackground) {
            try {
                $this->runUrlInBackground($method, $mainUrl, $normalized, $this->timeout);
            } catch (TelegramTransportException $e) {
                $this->recordError($e);

                throw $e;
            }

            return null;
        }

        $request = $this->multiCurl->addPost($mainUrl, $normalized);
        assert($request instanceof Curl);

        $this->multiCurl->start();

        $rawResponse = $request->rawResponse;
        if (is_string($rawResponse) && $rawResponse !== '') {
            $this->lastResponse = $rawResponse;
        }

        try {
            return $this->resolveCurlResponse($method, $request, $effectiveOptions->returnType);
        } catch (TelegramApiException|TelegramTransportException $e) {
            $this->recordError($e);

            throw $e;
        }
    }

    /**
     * Send multiple Telegram Bot API requests for the same method concurrently.
     *
     * @param array<int|string, array<string, mixed>> $requests
     *
     * @return array<int|string, mixed>
     *
     * @throws TelegramBatchException
     * @throws TelegramTransportException
     */
    public function sendBatch(string $method, array $requests, ?RequestOptions $options = null): array
    {
        $this->lastError = null;
        $this->lastResponse = null;

        if ($requests === []) {
            return [];
        }

        $effectiveOptions = $options ?? $this->defaultOptions;
        $mainUrl = $this->buildMethodUrl($method);

        $results = [];
        /** @var array<int|string, TelegramException> $errors */
        $errors = [];

        if ($effectiveOptions->runInBackground) {
            foreach ($requests as $key => $parameters) {
                try {
                    $this->runUrlInBackground($method, $mainUrl, $this->normalizeParameters($method, $parameters), $this->timeout);
                    $results[$key] = null;
                } catch (TelegramTransportException $e) {
                    $errors[$key] = $e;
                    $this->recordError($e);
                }
            }

            if ($errors !== []) {
                $batchException = new TelegramBatchException($method, $results, $errors);
                $this->lastError = $batchException;

                throw $batchException;
            }

            return $results;
        }

        /** @var array<int|string, array<string, mixed>> $normalizedRequests */
        $normalizedRequests = [];
        foreach ($requests as $key => $parameters) {
            try {
                $normalizedRequests[$key] = $this->normalizeParameters($method, $parameters);
            } catch (TelegramTransportException $e) {
                $this->recordError($e);

                throw $e;
            }
        }

        /** @var array<int|string, Curl> $queued */
        $queued = [];
        foreach ($normalizedRequests as $key => $normalized) {
            $request = $this->multiCurl->addPost($mainUrl, $normalized);
            assert($request instanceof Curl);
            $queued[$key] = $request;
        }

        $this->multiCurl->start();

        foreach ($queued as $key => $request) {
            $rawResponse = $request->rawResponse;
            if (is_string($rawResponse) && $rawResponse !== '') {
                $this->lastResponse = $rawResponse;
            }

            try {
                $results[$key] = $this->resolveCurlResponse($method, $request, $effectiveOptions->returnType);
            } catch (TelegramException $e) {
                $errors[$key] = $e;
                $this->recordError($e);
            }
        }

        if ($errors !== []) {
            $batchException = new TelegramBatchException($method, $results, $errors);
            $this->lastError = $batchException;

            throw $batchException;
        }

        return $results;
    }

    /**
     * Build a ReplyKeyboardMarkup payload array.
     *
     * @see https://core.telegram.org/bots/api#replykeyboardmarkup
     *
     * @param array<int, mixed> $keyboard
     *
     * @return array<string, mixed>
     */
    public static function replyKeyboardMarkup(
        array $keyboard,
        ?bool $isPersistent = null,
        ?bool $resizeKeyboard = null,
        ?bool $oneTimeKeyboard = null,
        ?string $inputFieldPlaceholder = null,
        ?bool $selective = null,
    ): array {
        return array_filter(
            [
                'keyboard' => $keyboard,
                'is_persistent' => $isPersistent,
                'resize_keyboard' => $resizeKeyboard,
                'one_time_keyboard' => $oneTimeKeyboard,
                'input_field_placeholder' => $inputFieldPlaceholder,
                'selective' => $selective,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }

    /**
     * Build an InlineKeyboardMarkup payload array.
     *
     * @see https://core.telegram.org/bots/api#inlinekeyboardmarkup
     *
     * @param array<int, mixed> $inlineKeyboard
     *
     * @return array{inline_keyboard: array<int, mixed>}
     */
    public static function inlineKeyboardMarkup(array $inlineKeyboard): array
    {
        return ['inline_keyboard' => $inlineKeyboard];
    }

    /**
     * Build a ReplyKeyboardRemove payload array.
     *
     * @see https://core.telegram.org/bots/api#replykeyboardremove
     *
     * @return array<string, mixed>
     */
    public static function replyKeyboardRemove(?bool $selective = null): array
    {
        return array_filter(
            [
                'remove_keyboard' => true,
                'selective' => $selective,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }

    /**
     * Build a ForceReply payload array.
     *
     * @see https://core.telegram.org/bots/api#forcereply
     *
     * @return array<string, mixed>
     */
    public static function forceReply(?string $inputFieldPlaceholder = null, ?bool $selective = null): array
    {
        return array_filter(
            [
                'force_reply' => true,
                'input_field_placeholder' => $inputFieldPlaceholder,
                'selective' => $selective,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }

    /**
     * Build a ReplyParameters payload array.
     *
     * @see https://core.telegram.org/bots/api#replyparameters
     *
     * @param array<int, array<string, mixed>>|null $quoteEntities
     *
     * @return array<string, mixed>
     */
    public static function replyParameters(
        int $messageId,
        int|string|null $chatId = null,
        ?bool $allowSendingWithoutReply = null,
        ?string $quote = null,
        ?string $quoteParseMode = null,
        ?array $quoteEntities = null,
        ?int $quotePosition = null,
        ?int $checklistTaskId = null,
    ): array {
        return array_filter(
            [
                'message_id' => $messageId,
                'chat_id' => $chatId,
                'allow_sending_without_reply' => $allowSendingWithoutReply,
                'quote' => $quote,
                'quote_parse_mode' => $quoteParseMode,
                'quote_entities' => $quoteEntities,
                'quote_position' => $quotePosition,
                'checklist_task_id' => $checklistTaskId,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }

    /**
     * Build a LinkPreviewOptions payload array.
     *
     * @see https://core.telegram.org/bots/api#linkpreviewoptions
     *
     * @return array<string, mixed>
     */
    public static function linkPreviewOptions(
        ?bool $isDisabled = null,
        ?string $url = null,
        ?bool $preferSmallMedia = null,
        ?bool $preferLargeMedia = null,
        ?bool $showAboveText = null,
    ): array {
        return array_filter(
            [
                'is_disabled' => $isDisabled,
                'url' => $url,
                'prefer_small_media' => $preferSmallMedia,
                'prefer_large_media' => $preferLargeMedia,
                'show_above_text' => $showAboveText,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }

    /**
     * Build a LinkPreviewOptions payload array with link previews disabled.
     *
     * @see https://core.telegram.org/bots/api#linkpreviewoptions
     *
     * @return array<string, mixed>
     */
    public static function disableLinkPreview(): array
    {
        return self::linkPreviewOptions(isDisabled: true);
    }

    /**
     * Check whether an IP address belongs to Telegram's webhook IP ranges.
     *
     * When $ip is omitted, only $_SERVER['REMOTE_ADDR'] is used (never spoofable
     * forwarding headers such as HTTP_CLIENT_IP or HTTP_X_FORWARDED_FOR).
     *
     * @param array<array-key, string> $allowedCidrs
     */
    public static function isTelegramIp(?string $ip = null, array $allowedCidrs = self::TELEGRAM_WEBHOOK_CIDRS): bool
    {
        if ($ip === null) {
            $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
                ? $_SERVER['REMOTE_ADDR']
                : '';
        }

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        foreach ($allowedCidrs as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether an IP address belongs to any official Telegram server/crawler IPv4/IPv6 range.
     *
     * @param array<array-key, string> $allowedCidrs
     */
    public static function isTelegramCrawlerIp(?string $ip = null, array $allowedCidrs = self::TELEGRAM_CIDRS): bool
    {
        return self::isTelegramIp($ip, $allowedCidrs);
    }

    /**
     * Verify the X-Telegram-Bot-Api-Secret-Token header using a timing-safe comparison.
     *
     * Fails closed (returns false) if $expectedToken is empty.
     */
    public static function verifyWebhookSecretToken(
        #[SensitiveParameter]
        string $expectedToken,
        #[SensitiveParameter]
        ?string $providedToken = null,
    ): bool {
        if ($expectedToken === '') {
            return false;
        }

        if ($providedToken === null) {
            $providedToken = isset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'])
                && is_string($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'])
                ? $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']
                : '';
        }

        if ($providedToken === '') {
            return false;
        }

        return hash_equals($expectedToken, $providedToken);
    }

    /**
     * Check whether the current/given request is a valid Telegram webhook request.
     *
     * @param array<array-key, string> $allowedCidrs
     */
    public static function isTelegramWebhook(
        #[SensitiveParameter]
        ?string $secretToken = null,
        ?string $ip = null,
        array $allowedCidrs = self::TELEGRAM_WEBHOOK_CIDRS,
    ): bool {
        if (!self::isTelegramIp($ip, $allowedCidrs)) {
            return false;
        }

        if ($secretToken !== null && !self::verifyWebhookSecretToken($secretToken)) {
            return false;
        }

        return true;
    }

    /**
     * Assert that the current/given request originates from Telegram webhook IP ranges
     * and optionally matches the X-Telegram-Bot-Api-Secret-Token header.
     *
     * @param array<array-key, string> $allowedCidrs
     *
     * @throws TelegramSecurityException
     */
    public static function assertTelegramWebhook(
        #[SensitiveParameter]
        ?string $secretToken = null,
        ?string $ip = null,
        array $allowedCidrs = self::TELEGRAM_WEBHOOK_CIDRS,
    ): void {
        if (!self::isTelegramIp($ip, $allowedCidrs)) {
            throw new TelegramSecurityException('Request IP address is not an allowed Telegram webhook IP.');
        }

        if ($secretToken !== null && !self::verifyWebhookSecretToken($secretToken)) {
            throw new TelegramSecurityException('Invalid or missing Telegram webhook secret token.');
        }
    }

    /**
     * Assert that the current/given request originates from an official Telegram IPv4/IPv6 range.
     *
     * @param array<array-key, string> $allowedCidrs
     *
     * @throws TelegramSecurityException
     */
    public static function assertTelegramCrawler(?string $ip = null, array $allowedCidrs = self::TELEGRAM_CIDRS): void
    {
        if (!self::isTelegramIp($ip, $allowedCidrs)) {
            throw new TelegramSecurityException('Request IP address is not an allowed Telegram IP.');
        }
    }

    /**
     * Resolve and validate a completed Curl request into the requested return type.
     *
     * @throws TelegramApiException
     * @throws TelegramTransportException
     */
    private function resolveCurlResponse(string $method, Curl $request, ReturnType $returnType): mixed
    {
        $rawResponse = $request->rawResponse;
        $curlErrorCode = is_int($request->curlErrorCode) ? $request->curlErrorCode : 0;
        $httpStatusCode = is_int($request->httpStatusCode) ? $request->httpStatusCode : 0;
        $transportErrorMessage = is_string($request->errorMessage) && $request->errorMessage !== ''
            ? $request->errorMessage
            : null;

        if (!is_string($rawResponse) || $rawResponse === '') {
            throw new TelegramTransportException(
                $transportErrorMessage ?? 'Empty response received from Telegram API.',
                $method,
                $curlErrorCode,
                $httpStatusCode,
                is_string($rawResponse) ? $rawResponse : null,
            );
        }

        try {
            $decodedArray = json_decode($rawResponse, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new TelegramTransportException(
                $transportErrorMessage ?? ('Invalid JSON response from Telegram API: ' . $e->getMessage()),
                $method,
                $curlErrorCode,
                $httpStatusCode,
                $rawResponse,
                $e,
            );
        }

        if (!is_array($decodedArray)) {
            throw new TelegramTransportException(
                $transportErrorMessage ?? 'Unexpected non-object JSON response from Telegram API.',
                $method,
                $curlErrorCode,
                $httpStatusCode,
                $rawResponse,
            );
        }

        /** @var array<string, mixed> $decodedArray */
        $ok = $decodedArray['ok'] ?? null;

        if ($ok === false) {
            $description = isset($decodedArray['description']) && is_string($decodedArray['description'])
                ? $decodedArray['description']
                : ($transportErrorMessage ?? $rawResponse);

            $apiErrorCode = isset($decodedArray['error_code']) && is_int($decodedArray['error_code'])
                ? $decodedArray['error_code']
                : $httpStatusCode;

            /** @var array<string, mixed>|null $responseParameters */
            $responseParameters = isset($decodedArray['parameters']) && is_array($decodedArray['parameters'])
                ? $decodedArray['parameters']
                : null;

            throw new TelegramApiException(
                $description,
                $method,
                $apiErrorCode,
                $responseParameters,
                $rawResponse,
                $decodedArray,
                $httpStatusCode,
            );
        }

        if ($ok !== true) {
            throw new TelegramTransportException(
                $transportErrorMessage ?? 'Unexpected Telegram API response missing ok=true.',
                $method,
                $curlErrorCode,
                $httpStatusCode,
                $rawResponse,
            );
        }

        return match ($returnType) {
            ReturnType::ResultArray => $decodedArray['result'] ?? null,
            ReturnType::ResultObject => $this->decodeResultObject($rawResponse),
            ReturnType::RawResponse => $rawResponse,
            ReturnType::ResponseArray => $decodedArray,
            ReturnType::ResponseObject => json_decode($rawResponse, false, 512, JSON_THROW_ON_ERROR),
        };
    }

    /**
     * Decode the raw JSON response as an object and return its result property (or null).
     *
     * @throws JsonException
     */
    private function decodeResultObject(string $rawResponse): mixed
    {
        $decodedObject = json_decode($rawResponse, false, 512, JSON_THROW_ON_ERROR);

        return is_object($decodedObject) && property_exists($decodedObject, 'result')
            ? $decodedObject->result
            : null;
    }

    /**
     * Encode an array payload as JSON with strict error checking.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws TelegramTransportException
     */
    private function encodeJson(string $method, array $data): string
    {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new TelegramTransportException(
                'Failed to JSON-encode request parameters: ' . $e->getMessage(),
                $method,
                0,
                0,
                null,
                $e,
            );
        }
    }

    /**
     * Normalize request parameters: drop null values, JSON-encode array values,
     * and stringify booleans ('true'/'false') consistently across request modes.
     *
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     *
     * @throws TelegramTransportException
     */
    private function normalizeParameters(string $method, array $parameters): array
    {
        $normalized = [];

        foreach ($parameters as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (is_array($value)) {
                $normalized[$key] = $this->encodeJson($method, $value);
            } elseif (is_bool($value)) {
                $normalized[$key] = $value ? 'true' : 'false';
            } else {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Build the full Bot API URL for a method.
     */
    private function buildMethodUrl(string $method): string
    {
        $testPrefix = $this->testEnvironment ? '/test' : '';

        return "{$this->apiUrl}/bot{$this->token}{$testPrefix}/{$method}";
    }

    /**
     * Record the last error and invoke the registered onError callback.
     */
    private function recordError(TelegramException $error): void
    {
        $this->lastError = $error;

        if ($this->errorHandler !== null) {
            ($this->errorHandler)($error);
        }
    }

    /**
     * Execute a fire-and-forget POST request in the background using a 0600 self-deleting curl config file.
     *
     * Avoids leaking bot tokens/payloads in process lists, bypasses shell argument length limits,
     * preserves UTF-8 regardless of system locale, and detaches stdin/stdout/stderr cleanly.
     *
     * @param array<string, mixed> $parameters
     *
     * @throws TelegramTransportException
     */
    private function runUrlInBackground(string $method, string $url, array $parameters, int $timeout = 60): void
    {
        if (!function_exists('exec')) {
            throw new TelegramTransportException('Cannot run background request: exec() is disabled.', $method);
        }

        $timeout = max(1, $timeout);
        $connectTimeout = min($this->connectTimeout, $timeout);

        $configLines = [
            'silent',
            'max-time = ' . $timeout,
            'connect-timeout = ' . $connectTimeout,
            'request = "POST"',
            'url = "' . self::escapeCurlConfigValue($url) . '"',
        ];

        if ($this->proxy !== null) {
            $proxyUrl = self::buildBackgroundProxyUrl($this->proxy, $this->proxyPort);
            $configLines[] = 'proxy = "' . self::escapeCurlConfigValue($proxyUrl) . '"';

            if ($this->proxyUsername !== null) {
                $proxyUser = $this->proxyPassword !== null
                    ? $this->proxyUsername . ':' . $this->proxyPassword
                    : $this->proxyUsername;
                $configLines[] = 'proxy-user = "' . self::escapeCurlConfigValue($proxyUser) . '"';
            }
        }

        foreach ($parameters as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (is_string($value) || is_int($value) || is_float($value)) {
                $configLines[] = 'form-string = "' . self::escapeCurlConfigValue($key . '=' . (string) $value) . '"';
            } elseif (is_bool($value)) {
                $boolValue = $value ? 'true' : 'false';
                $configLines[] = 'form-string = "' . self::escapeCurlConfigValue($key . '=' . $boolValue) . '"';
            } elseif ($value instanceof CURLFile) {
                $fileSpec = $key . '=@"' . self::escapeCurlFormQuoted($value->getFilename()) . '"';

                if ($value->getPostFilename() !== '') {
                    $fileSpec .= ';filename="' . self::escapeCurlFormQuoted($value->getPostFilename()) . '"';
                }

                if ($value->getMimeType() !== '') {
                    $fileSpec .= ';type=' . str_replace(["\r", "\n", ';'], '', $value->getMimeType());
                }

                $configLines[] = 'form = "' . self::escapeCurlConfigValue($fileSpec) . '"';
            } else {
                throw new TelegramTransportException(
                    sprintf("Unsupported parameter type '%s' for background request parameter '%s'.", get_debug_type($value), $key),
                    $method,
                );
            }
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'tg_bg_');
        if ($tmpFile === false) {
            throw new TelegramTransportException('Failed to create temporary curl config file for background request.', $method);
        }

        @chmod($tmpFile, 0600);

        $written = file_put_contents($tmpFile, implode("\n", $configLines) . "\n");
        if ($written === false) {
            @unlink($tmpFile);

            throw new TelegramTransportException('Failed to write temporary curl config file for background request.', $method);
        }

        $escapedTmp = escapeshellarg($tmpFile);
        $cmd = "sh -c 'curl --config \"\$1\" > /dev/null 2>&1; rm -f \"\$1\"' _ {$escapedTmp} < /dev/null > /dev/null 2>&1 &";

        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);

        if ($exitCode !== 0) {
            @unlink($tmpFile);

            throw new TelegramTransportException("Background curl command failed to launch with exit code {$exitCode}.", $method);
        }
    }

    /**
     * Build a proxy URL string for curl --config, handling IPv6 literals and existing ports.
     */
    private static function buildBackgroundProxyUrl(string $proxy, ?int $port): string
    {
        if ($port === null) {
            if (filter_var($proxy, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return '[' . $proxy . ']';
            }

            return $proxy;
        }

        if (filter_var($proxy, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '[' . $proxy . ']:' . $port;
        }

        if (str_contains($proxy, '://')) {
            $parsedPort = parse_url($proxy, PHP_URL_PORT);

            return $parsedPort !== null ? $proxy : rtrim($proxy, '/') . ':' . $port;
        }

        if (str_starts_with($proxy, '[')) {
            return preg_match('/^\[[^\]]+\]:\d+$/', $proxy) === 1 ? $proxy : $proxy . ':' . $port;
        }

        if (preg_match('/:\d+$/', $proxy) === 1) {
            return $proxy;
        }

        return $proxy . ':' . $port;
    }

    /**
     * Escape a value for placement inside double quotes in a curl --config file.
     */
    private static function escapeCurlConfigValue(string $value): string
    {
        return str_replace(
            ['\\', '"', "\t", "\n", "\r", "\v"],
            ['\\\\', '\\"', '\\t', '\\n', '\\r', '\\v'],
            $value,
        );
    }

    /**
     * Escape a value for placement inside double quotes within a curl --form directive.
     */
    private static function escapeCurlFormQuoted(string $value): string
    {
        return str_replace(
            ['\\', '"', "\r", "\n"],
            ['\\\\', '\\"', '', ''],
            $value,
        );
    }

    /**
     * Extract an integer value from a nested array path with strict int validation.
     *
     * @param array<array-key, mixed> $data
     * @param array<int, string> $path
     */
    private static function extractInt(array $data, array $path): ?int
    {
        $current = $data;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return is_int($current) ? $current : null;
    }

    /**
     * Check whether an IP address (IPv4 or IPv6) falls within a CIDR block or matches a single IP.
     */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        if (str_contains($cidr, '/')) {
            [$subnet, $prefixStr] = explode('/', $cidr, 2);
            if (preg_match('/^\d+$/', $prefixStr) !== 1) {
                return false;
            }
            $prefixLength = (int) $prefixStr;
        } else {
            $subnet = $cidr;
            $prefixLength = null;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        if ($prefixLength === null) {
            $prefixLength = $maxBits;
        }

        if ($prefixLength < 0 || $prefixLength > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($prefixLength, 8);
        $remainingBits = $prefixLength % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits > 0) {
            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
