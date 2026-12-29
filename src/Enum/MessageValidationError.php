<?php

declare(strict_types=1);

namespace App\Enum;

enum MessageValidationError: string
{
    case MissingField = 'missing_field';
    case InvalidFieldType = 'invalid_field_type';
    case InvalidFieldValue = 'invalid_field_value';
    case UnexpectedField = 'unexpected_field';
    case DuplicateField = 'duplicate_field';
    case InvalidJson = 'invalid_json';
    case InvalidStructure = 'invalid_structure';
    case IdentifierTooLong = 'identifier_too_long';
    case MessageTooLarge = 'message_too_large';
}
