<?php

declare(strict_types=1);

namespace App\Exception;

enum ErrorKey: string
{
    case InsufficientFunds = 'insufficient_funds';
    case BalanceOverflow = 'balance_overflow';
    case SelfTransfer = 'self_transfer';
    case HoldExists = 'hold_exists';
    case HoldNotFound = 'hold_not_found';
    case HoldClosed = 'hold_closed';
    case InvalidCurrency = 'invalid_currency';
    case InvalidAmount = 'invalid_amount';
    case InvalidIdentifier = 'invalid_identifier';
    case CurrencyMismatch = 'currency_mismatch';
    case InvalidState = 'invalid_state';
    case OperationConflict = 'operation_conflict';
    case OperationNotFound = 'operation_not_found';
    case InternalError = 'internal_error';
    case OutboxFailed = 'outbox_failed';
    case PublishFailed = 'publish_failed';
    case IncompatibleMessage = 'incompatible_message';
    case InvalidMessage = 'invalid_message';
    case MessageEncodingFailed = 'message_encoding_failed';
    case RetryFailed = 'retry_failed';
    case FailedNotFound = 'failed_not_found';
    case FailedConsumerForbidden = 'failed_consumer_forbidden';
    case BrokerUnavailable = 'broker_unavailable';
}
