<?php

declare(strict_types=1);

namespace StackScout\Engine;

enum DueReason: string
{
    case Disabled = 'disabled';
    case Inapplicable = 'inapplicable';
    case Manual = 'manual';
    case Offline = 'offline';
    case ClockReversal = 'clock_reversal';
    case Always = 'always';
    case Forced = 'forced';
    case FirstExecution = 'first_execution';
    case InputsChanged = 'inputs_changed';
    case Cooldown = 'cooldown';
    case Fresh = 'fresh';
    case Expired = 'expired';
}
