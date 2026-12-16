<?php

declare(strict_types=1);

namespace TelegramBot;

enum ReturnType: string
{
    case ResultArray = 'result_array';
    case ResultObject = 'result_object';
    case RawResponse = 'response';
    case ResponseArray = 'response_array';
    case ResponseObject = 'response_object';
}
