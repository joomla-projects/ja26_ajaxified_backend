<?php

namespace Joomla\Tests\Integration\Plugin\System\Autosave\Extension\Stub;

use Joomla\Input\Json;

final class AutosaveTestJson extends Json
{
    public function __construct(private readonly string $body)
    {
        parent::__construct([]);
    }

    public function getRaw()
    {
        return $this->body;
    }
}
