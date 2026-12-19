<?php

namespace App\Mcp\Code;

final class Search extends Program
{
    protected string $name = 'search';

    protected string $description = 'Run a JS function against operations (name to signature and description). Example: () => operations or () => Object.entries(operations).filter(([k]) => k.includes("photo")). No API calls.';
}
