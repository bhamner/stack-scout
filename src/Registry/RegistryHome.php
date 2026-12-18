<?php

declare(strict_types=1);

namespace StackScout\Registry;

final class RegistryHome
{
    public static function defaultDirectory(): string
    {
        $override = getenv('STACK_SCOUT_HOME');

        if (is_string($override) && $override !== '') {
            return $override;
        }

        $home = getenv('HOME');
        $home = is_string($home) && $home !== '' ? $home : sys_get_temp_dir();
        $config = getenv('XDG_CONFIG_HOME');
        $base = is_string($config) && $config !== '' ? $config : $home.DIRECTORY_SEPARATOR.'.config';

        return $base.DIRECTORY_SEPARATOR.'stack-scout';
    }
}
