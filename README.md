# PHP Telegram Bot API

This is a simple PHP package that provides an easy-to-use interface for the Telegram Bot API (https://core.telegram.org/bots). It is compliant with the November 22, 2026 Telegram Bot API update (version 10.5) and supports sending multiple requests at once.

## Requirements

To use PHP Telegram Bot API, you need the following:

- PHP 7.4 or higher
- MultiCurl and exec must be enabled in PHP
- Composer

## Installation

To install the package, use Composer:

```console
composer require alikm6/php-telegram-bot:v1.5.105
```

If you encounter error `it does not match your minimum-stability` during installation, run the following commands and try again:

```console
composer config minimum-stability dev
composer config prefer-stable true
```

## Usage

To use this package, you first need to create a Telegram object as follows:

```php
$tg = new TelegramBot\Telegram('your-bot-token');
```

### Parse Update
If you have set up a webhook for your bot, you can receive the information sent from Telegram to the server in the form of an array using the following code:

```php
$update = $tg->parseUpdate();
```

For more security, if you want to process only requests sent from Telegram servers and ignore other requests, you can use the following code at the beginning of your webhook file.

```php
TelegramBot\Telegram::limit_access_to_telegram_only();
```

In this case, if a request has not been sent from the Telegram servers, the php script will stop and the request will not be processed.

### Use of methods
You can use any of the Telegram Bot API methods, for example:

```php
$m = $tg->sendMessage([
      'chat_id' => 1233456,
      'text' => "Hello World"
]);
```

See https://core.telegram.org/bots/api for more information about available methods.

Nested array parameters (such as `reply_markup`, `reply_parameters`, `ephemeral_message_parameters`, `rich_message`, `permissions`, `commands`, etc.) are automatically JSON-encoded before being sent, so you can pass either raw PHP arrays or pre-encoded JSON strings.

Each method can receive an optional array of options for API requests:

```php
$options = [
    'send_error' => true,  // If set to true, errors will be sent to the specified chat ID as a Telegram message.
    'run_in_background' => false,  // If set to true, requests will be processed in the background and responses will not be returned to the caller.
    'return' => 'result_array',  // The type of result to return from API requests.
    'multi' => false,  // Set to true to explicitly send a batch of multiple requests (allows custom string keys).
];
```

The `return` option can have the following values:

- `result_array`: The 'result' key of the Telegram API response will be returned as an associative array.
- `result_object`: The 'result' key of the Telegram API response will be returned as an object.
- `response`: The raw response from the Telegram API will be returned as a string.
- `response_array`: The raw response from the Telegram API will be returned as an associative array.
- `response_object`: The raw response from the Telegram API will be returned as an object.

If `$options` is not set, then the default options will be applied.

### Sending Requests Simultaneously

To send several requests simultaneously, you can pass a list of requests to the method:

```php
$ms = $tg->sendMessage([
     [
          'chat_id' => 1233456,
          'text' => "Message 1"
     ],  [
          'chat_id' => 654321,
          'text' => "Message 2"
     ]
]);
```

If you want custom string keys in the returned responses array, pass `'multi' => true` in `$options`:

```php
$ms = $tg->sendMessage([
     'first' => [
          'chat_id' => 1233456,
          'text' => "Message 1"
     ],
     'second' => [
          'chat_id' => 654321,
          'text' => "Message 2"
     ]
], ['multi' => true]);
```

### Static Helpers

Helper methods are available for building common JSON-encoded Telegram objects:

- `Telegram::replyKeyboardMarkup(array $parameters)`
- `Telegram::inlineKeyboardMarkup(array $parameters)`
- `Telegram::replyKeyboardRemove(array $parameters = [])`
- `Telegram::forceReply(array $parameters = [])`
- `Telegram::replyParameters(array $parameters)`
- `Telegram::linkPreviewOptions(array $parameters = [])`
- `Telegram::disableLinkPreview()`
- `Telegram::ephemeralMessageParameters(array $parameters)`
- `Telegram::inputRichMessage(array $parameters)`

## License

This package is licensed under the MIT License. See the LICENSE file for details.
