<?php

namespace App\Mcp\Tools\Account;

use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get_editorial_pass')]
#[Description('Get editorial pass progress, validated counts and Studio preview link.')]
class GetEditorialPass extends EditorialTool
{
    public function handle(Request $request)
    {
        return $this->answer(fn () => $this->receipt($this->pass($request)));
    }
}
