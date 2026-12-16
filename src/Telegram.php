<?php

namespace TelegramBot;

use Curl\MultiCurl;
use CURLFile;
use ErrorException;
use InvalidArgumentException;

/**
 * Class representing a Telegram Bot API client.
 *
 * Class Version: 1.5.105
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
    public const TELEGRAM_WEBHOOK_CIDRS = [
        '149.154.160.0/20',
        '91.108.4.0/22',
    ];

    /**
     * All official Telegram server, DC, link-preview crawler, and media-fetcher IPv4/IPv6 ranges.
     *
     * @see https://core.telegram.org/resources/cidr.txt
     */
    public const TELEGRAM_CIDRS = [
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
    private int $connect_timeout = 10;

    private ?string $token;
    private ?string $ch_error_id;
    private string $api_url = 'https://api.telegram.org';
    private bool $test_environment = false;
    private ?string $proxy = null;
    private ?int $proxy_port = null;
    private ?string $proxy_username = null;
    private ?string $proxy_password = null;
    private ?string $last_response = null;
    private ?array $last_error = null;
    /** @var callable|null */
    private $error_handler = null;
    private bool $dispatching_error = false;
    public ?string $update_from = null;
    public ?string $update_from_chat = null;

    private array $default_options = [
        'send_error' => true,
        'run_in_background' => false,
        'return' => 'result_array', //result_array, result_object, response, response_array, response_object
        'multi' => false,
    ];

    private MultiCurl $MultiCurl;

    /**
     * Constructor method for the Telegram class.
     *
     * @param string|null $token The bot token to use for API requests.
     * @param mixed|null $ch_error_id The chat ID to send error messages to, or null to disable error reporting.
     * @param array $default_options An optional array of default options for API requests.
     *  $default_options can contain the following keys:
     *    - send_error (bool): If set to true, errors will be sent to the specified chat ID as a Telegram message.
     *    - run_in_background (bool): If set to true, requests will be processed in the background and responses will not be returned to the caller.
     *    - return (string): The type of result to return from API requests. Valid values are:
     *      - 'result_array': The 'result' key of the Telegram API response will be returned as an associative array.
     *      - 'result_object': The 'result' key of the Telegram API response will be returned as an object.
     *      - 'response': The raw response from the Telegram API will be returned as a string.
     *      - 'response_array': The raw response from the Telegram API will be returned as an associative array.
     *      - 'response_object': The raw response from the Telegram API will be returned as an object.
     *    - multi (bool): If set to true, $parameters is explicitly treated as a batch of multiple requests (allows custom string keys).
     */
    public function __construct(?string $token = null, $ch_error_id = null, array $default_options = [])
    {
        $this->token = $token;
        $this->ch_error_id = $ch_error_id !== null ? (string) $ch_error_id : null;

        $this->validate_options($default_options);

        foreach ($default_options as $key => $val) {
            $this->default_options[$key] = $val;
        }

        $this->MultiCurl = new MultiCurl();
        $this->MultiCurl->setTimeout($this->timeout);
        $this->MultiCurl->setConnectTimeout($this->connect_timeout);
    }

    /**
     * @param array $options
     *
     * @return void
     */
    private function validate_options(array $options): void
    {
        foreach ($options as $key => $val) {
            if ($key === 'send_error') {
                if (!is_bool($val)) {
                    throw new InvalidArgumentException("Invalid send_error option.");
                }
            } elseif ($key === 'run_in_background') {
                if (!is_bool($val)) {
                    throw new InvalidArgumentException("Invalid run_in_background option.");
                }
            } elseif ($key === 'multi') {
                if (!is_bool($val)) {
                    throw new InvalidArgumentException("Invalid multi option.");
                }
            } elseif ($key === 'return') {
                if (
                    !in_array($val, [
                        'result_array',
                        'result_object',
                        'response',
                        'response_array',
                        'response_object',
                    ], true)
                ) {
                    throw new InvalidArgumentException("Invalid return option.");
                }
            } else {
                throw new InvalidArgumentException("Invalid options.");
            }
        }
    }

    /**
     * @param int $timeout
     *
     * @return $this
     */
    public function setTimeout(int $timeout): self
    {
        $this->timeout = max(1, $timeout);

        $this->MultiCurl->setTimeout($this->timeout);

        return $this;
    }

    /**
     * Set the connection timeout in seconds (applies to both MultiCurl and background requests).
     *
     * @param int $timeout
     *
     * @return $this
     */
    public function setConnectTimeout(int $timeout): self
    {
        $this->connect_timeout = max(1, $timeout);

        $this->MultiCurl->setConnectTimeout($this->connect_timeout);

        return $this;
    }

    /**
     * Set a custom Bot API base URL (e.g. for a self-hosted Local Bot API Server).
     *
     * @param string $api_url
     *
     * @return $this
     */
    public function setApiUrl(string $api_url): self
    {
        $api_url = rtrim(trim($api_url), '/');

        if ($api_url === '' || filter_var($api_url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException("Invalid API URL.");
        }

        $this->api_url = $api_url;

        return $this;
    }

    /**
     * Enable or disable Telegram's test environment (/bot<token>/test/<method>).
     *
     * @param bool $enabled
     *
     * @return $this
     */
    public function useTestEnvironment(bool $enabled = true): self
    {
        $this->test_environment = $enabled;

        return $this;
    }

    /**
     * Configure or clear an HTTP/SOCKS proxy (applies to both MultiCurl and background requests).
     *
     * Pass null or an empty string to disable the proxy.
     *
     * @param string|null $proxy Proxy host or URL (e.g. 'http://127.0.0.1:8080' or 'socks5h://127.0.0.1:1080').
     * @param int|null $port Optional proxy port if not included in $proxy.
     * @param string|null $username Optional proxy username.
     * @param string|null $password Optional proxy password.
     *
     * @return $this
     */
    public function setProxy(?string $proxy, ?int $port = null, ?string $username = null, ?string $password = null): self
    {
        if ($proxy === null || $proxy === '') {
            $this->proxy = null;
            $this->proxy_port = null;
            $this->proxy_username = null;
            $this->proxy_password = null;

            $this->MultiCurl->setOpt(CURLOPT_PROXY, '');
            $this->MultiCurl->setOpt(CURLOPT_PROXYUSERPWD, '');

            return $this;
        }

        $this->proxy = $proxy;
        $this->proxy_port = $port;
        $this->proxy_username = $username;
        $this->proxy_password = $password;

        $this->MultiCurl->setProxy($proxy, $port, $username, $password);

        return $this;
    }

    /**
     * Register (or clear with null) a callback invoked on every API or transport error.
     *
     * Independent of the 'send_error' option; receives the structured error array.
     *
     * @param callable|null $handler
     *
     * @return $this
     */
    public function onError(?callable $handler): self
    {
        $this->error_handler = $handler;

        return $this;
    }

    /**
     * Get the raw response string from the most recent synchronous API call.
     *
     * @return string|null
     */
    public function getLastResponse(): ?string
    {
        return $this->last_response;
    }

    /**
     * Get structured error details from the most recent synchronous API call, or null if it succeeded.
     *
     * Keys: method, error_code, description, parameters, raw_response, request_key.
     *
     * @return array|null
     */
    public function getLastError(): ?array
    {
        return $this->last_error;
    }

    /**
     * Build the full download URL for a file_path returned by getFile().
     *
     * @param string $file_path
     *
     * @return string
     *
     * @throws ErrorException
     */
    public function getFileUrl(string $file_path): string
    {
        if (empty($this->token)) {
            throw new ErrorException("Token is empty.");
        }

        $test_prefix = $this->test_environment ? '/test' : '';

        return "{$this->api_url}/file/bot{$this->token}{$test_prefix}/" . ltrim($file_path, '/');
    }

    /**
     * @return false|string
     */
    public function getBotId()
    {
        if (empty($this->token) || strpos($this->token, ':') === false) {
            return false;
        }

        $tmp = explode(':', $this->token, 2);

        return $tmp[0] !== '' ? $tmp[0] : false;
    }

    /**
     * @param array|null $update
     *
     * @return false|array
     */
    public function parseUpdate(?array $update = null)
    {
        if (empty($update)) {
            $raw = file_get_contents('php://input');
            $update = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        }

        if (!is_array($update) || empty($update)) {
            return false;
        }

        $this->update_from = null;
        $this->update_from_chat = null;

        if (!empty($update['message'])) {
            $this->update_from_chat = isset($update['message']['chat']['id']) ? (string) $update['message']['chat']['id'] : null;
            $this->update_from = isset($update['message']['from']['id']) ? (string) $update['message']['from']['id'] : null;
        } elseif (!empty($update['edited_message'])) {
            $this->update_from_chat = isset($update['edited_message']['chat']['id']) ? (string) $update['edited_message']['chat']['id'] : null;
            $this->update_from = isset($update['edited_message']['from']['id']) ? (string) $update['edited_message']['from']['id'] : null;
        } elseif (!empty($update['channel_post'])) {
            $this->update_from_chat = isset($update['channel_post']['chat']['id']) ? (string) $update['channel_post']['chat']['id'] : null;
        } elseif (!empty($update['edited_channel_post'])) {
            $this->update_from_chat = isset($update['edited_channel_post']['chat']['id']) ? (string) $update['edited_channel_post']['chat']['id'] : null;
        } elseif (!empty($update['business_connection'])) {
            $this->update_from_chat = isset($update['business_connection']['user_chat_id']) ? (string) $update['business_connection']['user_chat_id'] : null;
            $this->update_from = isset($update['business_connection']['user']['id']) ? (string) $update['business_connection']['user']['id'] : null;
        } elseif (!empty($update['business_message'])) {
            $this->update_from_chat = isset($update['business_message']['chat']['id']) ? (string) $update['business_message']['chat']['id'] : null;
            $this->update_from = isset($update['business_message']['from']['id']) ? (string) $update['business_message']['from']['id'] : null;
        } elseif (!empty($update['edited_business_message'])) {
            $this->update_from_chat = isset($update['edited_business_message']['chat']['id']) ? (string) $update['edited_business_message']['chat']['id'] : null;
            $this->update_from = isset($update['edited_business_message']['from']['id']) ? (string) $update['edited_business_message']['from']['id'] : null;
        } elseif (!empty($update['deleted_business_messages'])) {
            $this->update_from_chat = isset($update['deleted_business_messages']['chat']['id']) ? (string) $update['deleted_business_messages']['chat']['id'] : null;
        } elseif (!empty($update['guest_message'])) {
            $this->update_from_chat = isset($update['guest_message']['chat']['id']) ? (string) $update['guest_message']['chat']['id'] : null;
            $this->update_from = isset($update['guest_message']['from']['id']) ? (string) $update['guest_message']['from']['id'] : null;
        } elseif (!empty($update['message_reaction'])) {
            $this->update_from_chat = isset($update['message_reaction']['chat']['id']) ? (string) $update['message_reaction']['chat']['id'] : null;
            $this->update_from = isset($update['message_reaction']['user']['id']) ? (string) $update['message_reaction']['user']['id'] : null;
        } elseif (!empty($update['message_reaction_count'])) {
            $this->update_from_chat = isset($update['message_reaction_count']['chat']['id']) ? (string) $update['message_reaction_count']['chat']['id'] : null;
        } elseif (!empty($update['inline_query'])) {
            $this->update_from = isset($update['inline_query']['from']['id']) ? (string) $update['inline_query']['from']['id'] : null;
        } elseif (!empty($update['chosen_inline_result'])) {
            $this->update_from = isset($update['chosen_inline_result']['from']['id']) ? (string) $update['chosen_inline_result']['from']['id'] : null;
        } elseif (!empty($update['callback_query'])) {
            if (isset($update['callback_query']['message']['chat']['id'])) {
                $this->update_from_chat = (string) $update['callback_query']['message']['chat']['id'];
            }
            $this->update_from = isset($update['callback_query']['from']['id']) ? (string) $update['callback_query']['from']['id'] : null;
        } elseif (!empty($update['widget_query'])) {
            if (isset($update['widget_query']['chat']['id'])) {
                $this->update_from_chat = (string) $update['widget_query']['chat']['id'];
            }
            $this->update_from = isset($update['widget_query']['from']['id']) ? (string) $update['widget_query']['from']['id'] : null;
        } elseif (!empty($update['shared_widget_query'])) {
            $this->update_from = isset($update['shared_widget_query']['from']['id']) ? (string) $update['shared_widget_query']['from']['id'] : null;
        } elseif (!empty($update['shipping_query'])) {
            $this->update_from = isset($update['shipping_query']['from']['id']) ? (string) $update['shipping_query']['from']['id'] : null;
        } elseif (!empty($update['pre_checkout_query'])) {
            $this->update_from = isset($update['pre_checkout_query']['from']['id']) ? (string) $update['pre_checkout_query']['from']['id'] : null;
        } elseif (!empty($update['purchased_paid_media'])) {
            $this->update_from = isset($update['purchased_paid_media']['from']['id']) ? (string) $update['purchased_paid_media']['from']['id'] : null;
        } elseif (!empty($update['poll_answer'])) {
            $this->update_from_chat = isset($update['poll_answer']['voter_chat']['id']) ? (string) $update['poll_answer']['voter_chat']['id'] : null;
            $this->update_from = isset($update['poll_answer']['user']['id']) ? (string) $update['poll_answer']['user']['id'] : null;
        } elseif (!empty($update['my_chat_member'])) {
            $this->update_from_chat = isset($update['my_chat_member']['chat']['id']) ? (string) $update['my_chat_member']['chat']['id'] : null;
            $this->update_from = isset($update['my_chat_member']['from']['id']) ? (string) $update['my_chat_member']['from']['id'] : null;
        } elseif (!empty($update['chat_member'])) {
            $this->update_from_chat = isset($update['chat_member']['chat']['id']) ? (string) $update['chat_member']['chat']['id'] : null;
            $this->update_from = isset($update['chat_member']['from']['id']) ? (string) $update['chat_member']['from']['id'] : null;
        } elseif (!empty($update['chat_join_request'])) {
            $this->update_from_chat = isset($update['chat_join_request']['chat']['id']) ? (string) $update['chat_join_request']['chat']['id'] : null;
            $this->update_from = isset($update['chat_join_request']['from']['id']) ? (string) $update['chat_join_request']['from']['id'] : null;
        } elseif (!empty($update['chat_boost'])) {
            $this->update_from_chat = isset($update['chat_boost']['chat']['id']) ? (string) $update['chat_boost']['chat']['id'] : null;
            $this->update_from = isset($update['chat_boost']['boost']['source']['user']['id']) ? (string) $update['chat_boost']['boost']['source']['user']['id'] : null;
        } elseif (!empty($update['removed_chat_boost'])) {
            $this->update_from_chat = isset($update['removed_chat_boost']['chat']['id']) ? (string) $update['removed_chat_boost']['chat']['id'] : null;
            $this->update_from = isset($update['removed_chat_boost']['source']['user']['id']) ? (string) $update['removed_chat_boost']['source']['user']['id'] : null;
        } elseif (!empty($update['managed_bot'])) {
            $this->update_from = isset($update['managed_bot']['user']['id']) ? (string) $update['managed_bot']['user']['id'] : null;
        } elseif (!empty($update['subscription'])) {
            $this->update_from = isset($update['subscription']['user']['id']) ? (string) $update['subscription']['user']['id'] : null;
        } elseif (!empty($update['stopped_message_generation'])) {
            $this->update_from_chat = isset($update['stopped_message_generation']['chat']['id']) ? (string) $update['stopped_message_generation']['chat']['id'] : null;
        }

        return $update;
    }

    /**
     * More information: https://core.telegram.org/bots/api#getupdates
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUpdates(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUpdates', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setwebhook
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setWebhook(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setWebhook', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletewebhook
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteWebhook(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteWebhook', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getwebhookinfo
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getWebhookInfo(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getWebhookInfo', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getme
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMe(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMe', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#logout
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function logOut(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('logOut', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#close
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function close(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('close', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#forwardmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function forwardMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('forwardMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#forwardmessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function forwardMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('forwardMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#copymessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function copyMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('copyMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#copymessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function copyMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('copyMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendphoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendPhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendPhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendlivephoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendLivePhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendLivePhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendaudio
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendAudio(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendAudio', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#senddocument
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendDocument(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendDocument', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendvideo
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendVideo(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendVideo', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendanimation
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendAnimation(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendAnimation', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendvoice
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendVoice(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendVoice', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendvideonote
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendVideoNote(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendVideoNote', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendwidget
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendWidget(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendWidget', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendsharedwidget
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendSharedWidget(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendSharedWidget', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendpaidmedia
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendPaidMedia(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendPaidMedia', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendmediagroup
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendMediaGroup(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendMediaGroup', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendlocation
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendLocation(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendLocation', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendvenue
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendVenue(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendVenue', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendcontact
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendContact(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendContact', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendpoll
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendPoll(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendPoll', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendchecklist
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendChecklist(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendChecklist', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#senddice
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendDice(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendDice', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendmessagedraft
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendMessageDraft(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendMessageDraft', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendchataction
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendChatAction(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendChatAction', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmessagereaction
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMessageReaction(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMessageReaction', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getuserprofilephotos
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUserProfilePhotos(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUserProfilePhotos', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getuserprofileaudios
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUserProfileAudios(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUserProfileAudios', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setuseremojistatus
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setUserEmojiStatus(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setUserEmojiStatus', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getfile
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getFile(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getFile', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#banchatmember
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function banChatMember(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('banChatMember', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unbanchatmember
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unbanChatMember(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unbanChatMember', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#restrictchatmember
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function restrictChatMember(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('restrictChatMember', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#promotechatmember
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function promoteChatMember(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('promoteChatMember', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatadministratorcustomtitle
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatAdministratorCustomTitle(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatAdministratorCustomTitle', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatmembertag
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatMemberTag(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatMemberTag', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#banchatsenderchat
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function banChatSenderChat(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('banChatSenderChat', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unbanchatsenderchat
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unbanChatSenderChat(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unbanChatSenderChat', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatpermissions
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatPermissions(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatPermissions', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#exportchatinvitelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function exportChatInviteLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('exportChatInviteLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#createchatinvitelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function createChatInviteLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('createChatInviteLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editchatinvitelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editChatInviteLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editChatInviteLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#createchatsubscriptioninvitelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function createChatSubscriptionInviteLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('createChatSubscriptionInviteLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editchatsubscriptioninvitelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editChatSubscriptionInviteLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editChatSubscriptionInviteLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#revokechatinvitelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function revokeChatInviteLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('revokeChatInviteLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#approvechatjoinrequest
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function approveChatJoinRequest(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('approveChatJoinRequest', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#declinechatjoinrequest
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function declineChatJoinRequest(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('declineChatJoinRequest', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answerchatjoinrequestquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerChatJoinRequestQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerChatJoinRequestQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendchatjoinrequestwebapp
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendChatJoinRequestWebApp(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendChatJoinRequestWebApp', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatphoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatPhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatPhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletechatphoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteChatPhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteChatPhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchattitle
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatTitle(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatTitle', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatdescription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatDescription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatDescription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#pinchatmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function pinChatMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('pinChatMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unpinchatmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unpinChatMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unpinChatMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unpinallchatmessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unpinAllChatMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unpinAllChatMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#leavechat
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function leaveChat(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('leaveChat', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchat
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChat(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChat', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchatadministrators
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChatAdministrators(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChatAdministrators', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchatmembercount
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChatMemberCount(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChatMemberCount', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchatmember
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChatMember(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChatMember', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchatsharethemebackdrops
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChatShareThemeBackdrops(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChatShareThemeBackdrops', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getuserpersonalchatmessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUserPersonalChatMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUserPersonalChatMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatstickerset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatStickerSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatStickerSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletechatstickerset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteChatStickerSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteChatStickerSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getforumtopiciconstickers
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getForumTopicIconStickers(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getForumTopicIconStickers', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#createforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function createForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('createForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#closeforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function closeForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('closeForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#reopenforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function reopenForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('reopenForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deleteforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unpinallforumtopicmessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unpinAllForumTopicMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unpinAllForumTopicMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editgeneralforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editGeneralForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editGeneralForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#closegeneralforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function closeGeneralForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('closeGeneralForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#reopengeneralforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function reopenGeneralForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('reopenGeneralForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#hidegeneralforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function hideGeneralForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('hideGeneralForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unhidegeneralforumtopic
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unhideGeneralForumTopic(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unhideGeneralForumTopic', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#unpinallgeneralforumtopicmessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function unpinAllGeneralForumTopicMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('unpinAllGeneralForumTopicMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answercallbackquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerCallbackQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerCallbackQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answerwidgetquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerWidgetQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerWidgetQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answerguestquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerGuestQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerGuestQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getuserchatboosts
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUserChatBoosts(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUserChatBoosts', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getbusinessconnection
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getBusinessConnection(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getBusinessConnection', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmanagedbottoken
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getManagedBotToken(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getManagedBotToken', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#replacemanagedbottoken
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function replaceManagedBotToken(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('replaceManagedBotToken', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmanagedbotaccesssettings
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getManagedBotAccessSettings(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getManagedBotAccessSettings', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmanagedbotaccesssettings
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setManagedBotAccessSettings(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setManagedBotAccessSettings', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmysettings
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMySettings(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMySettings', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmycommands
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMyCommands(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMyCommands', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletemycommands
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteMyCommands(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteMyCommands', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmycommands
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMyCommands(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMyCommands', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmyname
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMyName(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMyName', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmyname
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMyName(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMyName', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmydescription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMyDescription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMyDescription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmydescription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMyDescription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMyDescription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmyshortdescription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMyShortDescription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMyShortDescription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmyshortdescription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMyShortDescription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMyShortDescription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmyprofilephoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMyProfilePhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMyProfilePhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#removemyprofilephoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function removeMyProfilePhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('removeMyProfilePhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setchatmenubutton
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setChatMenuButton(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setChatMenuButton', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchatmenubutton
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChatMenuButton(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChatMenuButton', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setmydefaultadministratorrights
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setMyDefaultAdministratorRights(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setMyDefaultAdministratorRights', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmydefaultadministratorrights
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMyDefaultAdministratorRights(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMyDefaultAdministratorRights', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getavailablegifts
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getAvailableGifts(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getAvailableGifts', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendgift
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendGift(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendGift', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#giftpremiumsubscription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function giftPremiumSubscription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('giftPremiumSubscription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#verifyuser
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function verifyUser(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('verifyUser', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#verifychat
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function verifyChat(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('verifyChat', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#removeuserverification
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function removeUserVerification(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('removeUserVerification', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#removechatverification
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function removeChatVerification(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('removeChatVerification', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#readbusinessmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function readBusinessMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('readBusinessMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletebusinessmessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteBusinessMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteBusinessMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountname
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setBusinessAccountName(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setBusinessAccountName', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountusername
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setBusinessAccountUsername(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setBusinessAccountUsername', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountbio
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setBusinessAccountBio(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setBusinessAccountBio', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountprofilephoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setBusinessAccountProfilePhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setBusinessAccountProfilePhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#removebusinessaccountprofilephoto
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function removeBusinessAccountProfilePhoto(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('removeBusinessAccountProfilePhoto', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setbusinessaccountgiftsettings
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setBusinessAccountGiftSettings(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setBusinessAccountGiftSettings', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getbusinessaccountstarbalance
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getBusinessAccountStarBalance(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getBusinessAccountStarBalance', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#transferbusinessaccountstars
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function transferBusinessAccountStars(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('transferBusinessAccountStars', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getbusinessaccountgifts
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getBusinessAccountGifts(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getBusinessAccountGifts', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getusergifts
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUserGifts(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUserGifts', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getchatgifts
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getChatGifts(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getChatGifts', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getuniquegift
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getUniqueGift(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getUniqueGift', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#convertgifttostars
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function convertGiftToStars(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('convertGiftToStars', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#upgradegift
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function upgradeGift(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('upgradeGift', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#transfergift
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function transferGift(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('transferGift', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletebusinessaccountgift
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteBusinessAccountGift(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteBusinessAccountGift', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#poststory
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function postStory(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('postStory', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#repoststory
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function repostStory(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('repostStory', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editstory
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editStory(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editStory', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletestory
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteStory(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteStory', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answerwebappquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerWebAppQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerWebAppQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#savepreparedinlinemessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function savePreparedInlineMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('savePreparedInlineMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#savepreparedkeyboardbutton
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function savePreparedKeyboardButton(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('savePreparedKeyboardButton', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagetext
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageText(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageText', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagecaption
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageCaption(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageCaption', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagemedia
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageMedia(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageMedia', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagelivelocation
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageLiveLocation(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageLiveLocation', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#stopmessagelivelocation
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function stopMessageLiveLocation(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('stopMessageLiveLocation', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagechecklist
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageChecklist(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageChecklist', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagewidgetdata
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageWidgetData(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageWidgetData', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editsharedwidgetdata
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editSharedWidgetData(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editSharedWidgetData', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editmessagereplymarkup
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editMessageReplyMarkup(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editMessageReplyMarkup', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#stoppoll
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function stopPoll(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('stopPoll', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagetext
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editEphemeralMessageText(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editEphemeralMessageText', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagemedia
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editEphemeralMessageMedia(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editEphemeralMessageMedia', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagecaption
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editEphemeralMessageCaption(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editEphemeralMessageCaption', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#editephemeralmessagereplymarkup
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editEphemeralMessageReplyMarkup(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editEphemeralMessageReplyMarkup', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#approvesuggestedpost
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function approveSuggestedPost(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('approveSuggestedPost', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#declinesuggestedpost
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function declineSuggestedPost(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('declineSuggestedPost', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletemessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletemessages
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteMessages(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteMessages', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deleteephemeralmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteEphemeralMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteEphemeralMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletemessagereaction
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteMessageReaction(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteMessageReaction', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deleteallmessagereactions
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteAllMessageReactions(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteAllMessageReactions', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendsticker
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendSticker(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendSticker', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getstickerset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getStickerSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getStickerSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getcustomemojistickers
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getCustomEmojiStickers(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getCustomEmojiStickers', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#uploadstickerfile
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function uploadStickerFile(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('uploadStickerFile', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#createnewstickerset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function createNewStickerSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('createNewStickerSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#addstickertoset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function addStickerToSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('addStickerToSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setstickerpositioninset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setStickerPositionInSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setStickerPositionInSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletestickerfromset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteStickerFromSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteStickerFromSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#replacestickerinset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function replaceStickerInSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('replaceStickerInSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setstickeremojilist
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setStickerEmojiList(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setStickerEmojiList', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setstickerkeywords
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setStickerKeywords(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setStickerKeywords', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setstickermaskposition
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setStickerMaskPosition(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setStickerMaskPosition', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setstickersettitle
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setStickerSetTitle(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setStickerSetTitle', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setstickersetthumbnail
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setStickerSetThumbnail(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setStickerSetThumbnail', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setcustomemojistickersetthumbnail
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setCustomEmojiStickerSetThumbnail(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setCustomEmojiStickerSetThumbnail', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#deletestickerset
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function deleteStickerSet(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('deleteStickerSet', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendrichmessage
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendRichMessage(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendRichMessage', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendrichmessagedraft
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendRichMessageDraft(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendRichMessageDraft', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answerinlinequery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerInlineQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerInlineQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendinvoice
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendInvoice(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendInvoice', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#createinvoicelink
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function createInvoiceLink(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('createInvoiceLink', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answershippingquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerShippingQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerShippingQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#answerprecheckoutquery
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function answerPreCheckoutQuery(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('answerPreCheckoutQuery', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getmystarbalance
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getMyStarBalance(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getMyStarBalance', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getstartransactions
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getStarTransactions(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getStarTransactions', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#refundstarpayment
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function refundStarPayment(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('refundStarPayment', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#edituserstarsubscription
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function editUserStarSubscription(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('editUserStarSubscription', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setpassportdataerrors
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setPassportDataErrors(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setPassportDataErrors', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#sendgame
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendGame(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('sendGame', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#setgamescore
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function setGameScore(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('setGameScore', $parameters, $options);
    }

    /**
     * More information: https://core.telegram.org/bots/api#getgamehighscores
     *
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function getGameHighScores(array $parameters = [], array $options = [])
    {
        return $this->sendMethod('getGameHighScores', $parameters, $options);
    }

    /**
     * @param string $method_name The API method to call.
     * @param array $parameters An associative array of parameters to pass to the API method.
     * @param array $options An array of options for this specific API request.
     *  $options can contain the same keys as $default_options.
     *
     * @return mixed|bool|null The result of the API request, as specified by the 'return' option.
     *
     * @throws ErrorException
     */
    public function sendMethod(string $method_name, array $parameters = [], array $options = [])
    {
        if (empty($this->token)) {
            throw new ErrorException("Token is empty.");
        }

        $this->validate_options($options);

        foreach ($this->default_options as $key => $option) {
            if (!isset($options[$key])) {
                $options[$key] = $option;
            }
        }

        $main_url = $this->build_method_url($method_name);

        $is_multi = $this->is_multi_request($parameters, (bool) $options['multi']);

        if ($is_multi && empty($parameters)) {
            return [];
        }

        if (!$options['run_in_background']) {
            if (!$this->dispatching_error) {
                $this->last_response = null;
                $this->last_error = null;
            }

            $requests = [];

            if (!$is_multi) {
                $requests[] = $this->MultiCurl->addPost($main_url, $this->normalize_parameters($parameters));
            } else {
                foreach ($parameters as $key => $p) {
                    $requests[$key] = $this->MultiCurl->addPost($main_url, $this->normalize_parameters($p));
                }
            }

            $this->MultiCurl->start();

            $responses = [];

            foreach ($requests as $request_key => $request) {
                if (empty($request->rawResponse)) {
                    $response = false;

                    $error = [
                        'method' => $method_name,
                        'error_code' => !empty($request->errorCode) ? (int) $request->errorCode : null,
                        'description' => !empty($request->errorMessage) ? (string) $request->errorMessage : 'Response is empty!',
                        'parameters' => null,
                        'raw_response' => null,
                        'request_key' => $request_key,
                    ];

                    $this->record_error($error);

                    if ($options['send_error']) {
                        $this->dispatch_send_error("Response is empty!", $request->errorCode);
                    }
                } else {
                    $raw_response = (string) $request->rawResponse;
                    $response = $raw_response;

                    if (!$this->dispatching_error) {
                        $this->last_response = $raw_response;
                    }

                    $decoded_array = json_decode($raw_response, true);
                    $is_api_error = !empty($request->error)
                        || (is_array($decoded_array) && isset($decoded_array['ok']) && !$decoded_array['ok']);

                    if ($is_api_error) {
                        $error = [
                            'method' => $method_name,
                            'error_code' => is_array($decoded_array) && isset($decoded_array['error_code'])
                                ? (int) $decoded_array['error_code']
                                : (!empty($request->errorCode) ? (int) $request->errorCode : null),
                            'description' => is_array($decoded_array) && isset($decoded_array['description'])
                                ? (string) $decoded_array['description']
                                : (!empty($request->errorMessage) ? (string) $request->errorMessage : $raw_response),
                            'parameters' => is_array($decoded_array) && isset($decoded_array['parameters']) && is_array($decoded_array['parameters'])
                                ? $decoded_array['parameters']
                                : null,
                            'raw_response' => $raw_response,
                            'request_key' => $request_key,
                        ];

                        $this->record_error($error);

                        if ($options['send_error']) {
                            $error_message = !is_array($decoded_array)
                                ? $raw_response
                                : print_r($decoded_array, true);

                            $this->dispatch_send_error($error_message);
                        }
                    }

                    if ($options['return'] === 'response_array') {
                        $response = $decoded_array;
                    } elseif ($options['return'] === 'response_object') {
                        $response = json_decode($raw_response);
                    } elseif ($options['return'] === 'result_object') {
                        $response_object = json_decode($raw_response);

                        if (
                            !is_object($response_object)
                            || empty($response_object->ok)
                            || !property_exists($response_object, 'result')
                        ) {
                            $response = false;
                        } else {
                            $response = $response_object->result;
                        }
                    } elseif ($options['return'] === 'result_array') {
                        if (
                            !is_array($decoded_array)
                            || empty($decoded_array['ok'])
                            || !array_key_exists('result', $decoded_array)
                        ) {
                            $response = false;
                        } else {
                            $response = $decoded_array['result'];
                        }
                    }
                }

                $responses[$request_key] = $response;
            }

            if ($is_multi) {
                return $responses;
            } else {
                return $responses[array_key_first($responses)];
            }
        } else {
            if (!$is_multi) {
                return $this->run_url_in_background($main_url, $this->normalize_parameters($parameters), null, $this->timeout);
            } else {
                $response = [];
                foreach ($parameters as $key => $p) {
                    $response[$key] = $this->run_url_in_background($main_url, $this->normalize_parameters($p), null, $this->timeout);
                }
                return $response;
            }
        }
    }

    /**
     * More information: https://core.telegram.org/bots/api#replykeyboardmarkup
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function replyKeyboardMarkup(array $parameters): string
    {
        return self::encode_json($parameters);
    }

    /**
     * More information: https://core.telegram.org/bots/api#inlinekeyboardmarkup
     *
     * Accepts either a full InlineKeyboardMarkup array (e.g. ['inline_keyboard' => [...], 'force_reply' => true])
     * or an array of button rows directly.
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function inlineKeyboardMarkup(array $parameters): string
    {
        if (!array_key_exists('inline_keyboard', $parameters)) {
            $parameters = ['inline_keyboard' => $parameters];
        }

        return self::encode_json($parameters);
    }

    /**
     * More information: https://core.telegram.org/bots/api#replykeyboardremove
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function replyKeyboardRemove(array $parameters = []): string
    {
        return self::encode_json(array_merge(['remove_keyboard' => true, 'selective' => false], $parameters));
    }

    /**
     * More information: https://core.telegram.org/bots/api#forcereply
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function forceReply(array $parameters = []): string
    {
        return self::encode_json(array_merge(['force_reply' => true, 'selective' => false], $parameters));
    }

    /**
     * More information: https://core.telegram.org/bots/api#replyparameters
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function replyParameters(array $parameters): string
    {
        return self::encode_json($parameters);
    }

    /**
     * More information: https://core.telegram.org/bots/api#linkpreviewoptions
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function linkPreviewOptions(array $parameters = []): string
    {
        return self::encode_json($parameters);
    }

    /**
     * More information: https://core.telegram.org/bots/api#linkpreviewoptions
     *
     * @return string
     */
    public static function disableLinkPreview(): string
    {
        return self::linkPreviewOptions(['is_disabled' => true]);
    }

    /**
     * More information: https://core.telegram.org/bots/api#ephemeralmessageparameters
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function ephemeralMessageParameters(array $parameters): string
    {
        return self::encode_json($parameters);
    }

    /**
     * More information: https://core.telegram.org/bots/api#inputrichmessage
     *
     * @param array $parameters
     *
     * @return string
     */
    public static function inputRichMessage(array $parameters): string
    {
        return self::encode_json($parameters);
    }

    /**
     * @param array $data
     *
     * @return string
     */
    private static function encode_json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }


    /**
     * @param string $error_message
     * @param int|null $error_code
     *
     * @return bool
     *
     * @throws ErrorException
     */
    public function send_error(string $error_message, ?int $error_code = null): bool
    {
        if ($error_code !== null) {
            $error_message .= "\nCode: {$error_code}";
        }

        $error_message = self::truncate_text($error_message, 4096);

        if ($this->update_from_chat !== null) {
            $this->sendMessage(["chat_id" => $this->update_from_chat, 'text' => $error_message], ['send_error' => false]);
        } elseif ($this->update_from !== null) {
            $this->sendMessage(["chat_id" => $this->update_from, 'text' => $error_message], ['send_error' => false]);
        }

        if ($this->ch_error_id !== null && $this->ch_error_id != $this->update_from_chat && $this->ch_error_id != $this->update_from) {
            $this->sendMessage(["chat_id" => $this->ch_error_id, 'text' => $error_message], ['send_error' => false]);
        }

        return true;
    }

    /**
     * Truncate text safely to a maximum character length.
     *
     * @param string $text
     * @param int $max_length
     *
     * @return string
     */
    private static function truncate_text(string $text, int $max_length): string
    {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') <= $max_length) {
                return $text;
            }

            return mb_substr($text, 0, $max_length, 'UTF-8');
        }

        if (strlen($text) <= $max_length) {
            return $text;
        }

        return substr($text, 0, $max_length);
    }

    /**
     * Determine whether $parameters represents a multi-request batch.
     *
     * @param array $parameters
     * @param bool $explicit_multi
     *
     * @return bool
     *
     * @throws ErrorException
     */
    private function is_multi_request(array $parameters, bool $explicit_multi = false): bool
    {
        if ($explicit_multi) {
            foreach ($parameters as $item) {
                if (!is_array($item)) {
                    throw new ErrorException("Invalid parameters.");
                }
            }

            return true;
        }

        if (empty($parameters) || !$this->is_list_array($parameters)) {
            return false;
        }

        foreach ($parameters as $item) {
            if (!is_array($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * PHP 7.4-compatible check for whether an array is a 0-indexed sequential list.
     *
     * @param array $array
     *
     * @return bool
     */
    private function is_list_array(array $array): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($array);
        }

        $expected_key = 0;
        foreach ($array as $key => $_) {
            if ($key !== $expected_key) {
                return false;
            }
            $expected_key++;
        }

        return true;
    }

    /**
     * Normalize request parameters: drop null values and JSON-encode array values.
     *
     * @param array $parameters
     *
     * @return array
     */
    private function normalize_parameters(array $parameters): array
    {
        $normalized = [];

        foreach ($parameters as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (is_array($value)) {
                $normalized[$key] = self::encode_json($value);
            } else {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Build the full Bot API URL for a method.
     *
     * @param string $method_name
     *
     * @return string
     */
    private function build_method_url(string $method_name): string
    {
        $test_prefix = $this->test_environment ? '/test' : '';

        return "{$this->api_url}/bot{$this->token}{$test_prefix}/{$method_name}";
    }

    /**
     * Record the last error and invoke the registered onError callback without recursion.
     *
     * @param array $error
     *
     * @return void
     */
    private function record_error(array $error): void
    {
        if ($this->dispatching_error) {
            return;
        }

        $this->last_error = $error;

        if ($this->error_handler !== null) {
            $this->dispatching_error = true;

            try {
                ($this->error_handler)($error);
            } finally {
                $this->dispatching_error = false;
            }
        }
    }

    /**
     * Send an error message via Telegram without clobbering last_error/last_response or recursing.
     *
     * @param string $error_message
     * @param int|null $error_code
     *
     * @return void
     *
     * @throws ErrorException
     */
    private function dispatch_send_error(string $error_message, ?int $error_code = null): void
    {
        if ($this->dispatching_error) {
            return;
        }

        $this->dispatching_error = true;

        try {
            $this->send_error($error_message, $error_code);
        } finally {
            $this->dispatching_error = false;
        }
    }

    /**
     * Execute a fire-and-forget POST request in the background using a 0600 self-deleting curl config file.
     *
     * Avoids leaking bot tokens/payloads in process lists, bypasses shell argument length limits,
     * preserves UTF-8 regardless of system locale, and detaches stdin/stdout/stderr cleanly.
     *
     * @param string $url
     * @param array|null $parameters An associative array of parameters to pass to the url.
     * @param array|null $headers
     * @param int $timeout
     *
     * @return bool
     */
    private function run_url_in_background(string $url, ?array $parameters = null, ?array $headers = null, int $timeout = 60): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $timeout = max(1, $timeout);
        $connect_timeout = min($this->connect_timeout, $timeout);

        $config_lines = [
            'silent',
            'max-time = ' . $timeout,
            'connect-timeout = ' . $connect_timeout,
            'request = "POST"',
            'url = "' . self::escape_curl_config_value($url) . '"',
        ];

        if ($this->proxy !== null) {
            $proxy_url = $this->proxy;
            if ($this->proxy_port !== null) {
                $proxy_url .= ':' . $this->proxy_port;
            }
            $config_lines[] = 'proxy = "' . self::escape_curl_config_value($proxy_url) . '"';

            if ($this->proxy_username !== null && $this->proxy_password !== null) {
                $config_lines[] = 'proxy-user = "' . self::escape_curl_config_value($this->proxy_username . ':' . $this->proxy_password) . '"';
            }
        }

        if (!empty($headers)) {
            foreach ($headers as $header) {
                if (!is_string($header)) {
                    return false;
                }

                $config_lines[] = 'header = "' . self::escape_curl_config_value($header) . '"';
            }
        }

        if (!empty($parameters)) {
            foreach ($parameters as $key => $p) {
                if ($p === null) {
                    continue;
                }

                $key_str = (string) $key;

                if (is_string($p) || is_numeric($p)) {
                    $config_lines[] = 'form-string = "' . self::escape_curl_config_value($key_str . '=' . (string) $p) . '"';
                } elseif (is_bool($p)) {
                    $bool_value = $p ? 'true' : 'false';
                    $config_lines[] = 'form-string = "' . self::escape_curl_config_value($key_str . '=' . $bool_value) . '"';
                } elseif ($p instanceof CURLFile) {
                    $file_spec = $key_str . '=@"' . self::escape_curl_form_quoted($p->getFilename()) . '"';

                    if ($p->getPostFilename() !== '') {
                        $file_spec .= ';filename="' . self::escape_curl_form_quoted($p->getPostFilename()) . '"';
                    }

                    if ($p->getMimeType() !== '') {
                        $file_spec .= ';type=' . str_replace(["\r", "\n", ';'], '', $p->getMimeType());
                    }

                    $config_lines[] = 'form = "' . self::escape_curl_config_value($file_spec) . '"';
                } else {
                    return false;
                }
            }
        }

        $tmp_file = tempnam(sys_get_temp_dir(), 'tg_bg_');
        if ($tmp_file === false) {
            return false;
        }

        @chmod($tmp_file, 0600);

        $written = file_put_contents($tmp_file, implode("\n", $config_lines) . "\n");
        if ($written === false) {
            @unlink($tmp_file);

            return false;
        }

        $escaped_tmp = escapeshellarg($tmp_file);
        $cmd = "sh -c 'curl --config \"\$1\" > /dev/null 2>&1; rm -f \"\$1\"' _ {$escaped_tmp} < /dev/null > /dev/null 2>&1 &";

        $output = [];
        $exit_code = 0;
        exec($cmd, $output, $exit_code);

        if ($exit_code !== 0) {
            @unlink($tmp_file);

            return false;
        }

        return true;
    }

    /**
     * Escape a value for placement inside double quotes in a curl --config file.
     *
     * @param string $value
     *
     * @return string
     */
    private static function escape_curl_config_value(string $value): string
    {
        return str_replace(
            ['\\', '"', "\t", "\n", "\r", "\v"],
            ['\\\\', '\\"', '\\t', '\\n', '\\r', '\\v'],
            $value
        );
    }

    /**
     * Escape a value for placement inside double quotes within a curl --form directive.
     *
     * @param string $value
     *
     * @return string
     */
    private static function escape_curl_form_quoted(string $value): string
    {
        return str_replace(
            ['\\', '"', "\r", "\n"],
            ['\\\\', '\\"', '', ''],
            $value
        );
    }

    /**
     * Check whether an IP address belongs to Telegram's webhook IP ranges.
     *
     * When $ip is omitted, only $_SERVER['REMOTE_ADDR'] is used (never spoofable
     * forwarding headers such as HTTP_CLIENT_IP or HTTP_X_FORWARDED_FOR).
     *
     * @param string|null $ip
     * @param array $allowed_cidrs
     *
     * @return bool
     */
    public static function isTelegramIp(?string $ip = null, array $allowed_cidrs = self::TELEGRAM_WEBHOOK_CIDRS): bool
    {
        if ($ip === null) {
            $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
                ? $_SERVER['REMOTE_ADDR']
                : '';
        }

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        foreach ($allowed_cidrs as $cidr) {
            if (is_string($cidr) && self::ip_in_cidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify the X-Telegram-Bot-Api-Secret-Token header using a timing-safe comparison.
     *
     * Fails closed (returns false) if $expected_token is empty.
     *
     * @param string $expected_token
     * @param string|null $provided_token
     *
     * @return bool
     */
    public static function verifyWebhookSecretToken(string $expected_token, ?string $provided_token = null): bool
    {
        if ($expected_token === '') {
            return false;
        }

        if ($provided_token === null) {
            $provided_token = isset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'])
                && is_string($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'])
                ? $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']
                : '';
        }

        if ($provided_token === '') {
            return false;
        }

        return hash_equals($expected_token, $provided_token);
    }

    /**
     * Restrict access to requests originating from Telegram webhook IP ranges
     * and optionally verify the X-Telegram-Bot-Api-Secret-Token header.
     *
     * Trusts only $_SERVER['REMOTE_ADDR'] (restored by the web server when behind
     * a reverse proxy/CDN such as Cloudflare) and terminates with HTTP 403 Forbidden
     * on failure. Passing an empty string for $secret_token fails closed.
     *
     * @param string|null $secret_token Optional expected webhook secret token (null skips token check).
     * @param array $allowed_cidrs Allowed CIDR ranges (defaults to official Telegram webhook CIDRs).
     *
     * @return void
     */
    public static function limit_access_to_telegram_only(
        ?string $secret_token = null,
        array $allowed_cidrs = self::TELEGRAM_WEBHOOK_CIDRS
    ): void {
        if (!self::isTelegramIp(null, $allowed_cidrs)) {
            http_response_code(403);
            die('Forbidden');
        }

        if ($secret_token !== null && !self::verifyWebhookSecretToken($secret_token)) {
            http_response_code(403);
            die('Forbidden');
        }
    }

    /**
     * Restrict access to requests originating from any official Telegram IPv4/IPv6 range
     * (suitable for link-preview/attach redirects and Bot API media download endpoints).
     *
     * Trusts only $_SERVER['REMOTE_ADDR'] and terminates with HTTP 403 Forbidden on failure.
     *
     * @param array $allowed_cidrs Allowed CIDR ranges (defaults to all official Telegram CIDRs).
     *
     * @return void
     */
    public static function limit_access_to_telegram_crawler(array $allowed_cidrs = self::TELEGRAM_CIDRS): void
    {
        self::limit_access_to_telegram_only(null, $allowed_cidrs);
    }

    /**
     * Check whether an IP address (IPv4 or IPv6) falls within a CIDR block or matches a single IP.
     *
     * @param string $ip
     * @param string $cidr
     *
     * @return bool
     */
    private static function ip_in_cidr(string $ip, string $cidr): bool
    {
        if (strpos($cidr, '/') !== false) {
            [$subnet, $prefix_str] = explode('/', $cidr, 2);
            if (preg_match('/^\d+$/', $prefix_str) !== 1) {
                return false;
            }
            $prefix_length = (int) $prefix_str;
        } else {
            $subnet = $cidr;
            $prefix_length = null;
        }

        $ip_bin = @inet_pton($ip);
        $subnet_bin = @inet_pton($subnet);

        if ($ip_bin === false || $subnet_bin === false || strlen($ip_bin) !== strlen($subnet_bin)) {
            return false;
        }

        $max_bits = strlen($ip_bin) * 8;
        if ($prefix_length === null) {
            $prefix_length = $max_bits;
        }

        if ($prefix_length < 0 || $prefix_length > $max_bits) {
            return false;
        }

        $full_bytes = intdiv($prefix_length, 8);
        $remaining_bits = $prefix_length % 8;

        if ($full_bytes > 0 && substr($ip_bin, 0, $full_bytes) !== substr($subnet_bin, 0, $full_bytes)) {
            return false;
        }

        if ($remaining_bits > 0) {
            $mask = (0xFF << (8 - $remaining_bits)) & 0xFF;
            if ((ord($ip_bin[$full_bytes]) & $mask) !== (ord($subnet_bin[$full_bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
