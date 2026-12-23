<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Support;

/**
 * Where the password of the demo account comes from.
 *
 * The seeder resolves the password and the command reports where it
 * came from. Both speak about it with this value, so the source can
 * never be misspelled and an unknown source can never be reported as
 * the wrong one.
 */
enum DemoPasswordSource: string
{
    /**
     * The default password of the demo, the one that is published.
     */
    case Default = 'default';

    /**
     * The password that was chosen with the option of the command.
     */
    case Option = 'option';

    /**
     * The password that was chosen with the environment.
     */
    case Environment = 'environment';
}
