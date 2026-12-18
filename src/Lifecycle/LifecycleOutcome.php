<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

enum LifecycleOutcome: string
{
    case Succeeded = 'succeeded';
    case CredentialsMissing = 'credentials_missing';
    case AuthenticationFailed = 'authentication_failed';
    case Unavailable = 'unavailable';
    case Invalid = 'invalid';
    case Incomplete = 'incomplete';
}
