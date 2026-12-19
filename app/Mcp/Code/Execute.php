<?php

namespace App\Mcp\Code;

final class Execute extends Program
{
    protected string $name = 'execute';

    protected string $description = 'Run a JS function using synchronous vora.call(name, args). Example: () => vora.call("list_uploads", {}).files.length. Return JSON up to 64 KiB. Max 12 calls, 1 MiB of replies. No network or files. Return review links for the human to confirm.';
}
