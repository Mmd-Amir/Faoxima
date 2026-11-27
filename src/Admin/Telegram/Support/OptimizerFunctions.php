<?php

namespace Faoxima\Admin\Telegram\Support;

/**
 * Handler stage. Inherited by value: $adminExecution.
 * Inherited or exported by reference: none.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class OptimizerFunctions
{
    public static function handle(
        $adminExecution
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        return true;
    }
}
