<?php

declare(strict_types=1);

namespace demo;

use pocketmine\plugin\PluginBase;

final class Main extends PluginBase
{
    protected function onEnable(): void
    {
        $this->getLogger()->info('enabled');
    }
}
