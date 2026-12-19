<?php

namespace App\Mcp\Code;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

abstract class Program extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return ['code' => $schema->string()->max(8192)->required()];
    }

    public function handle(Request $request, Runner $runner, Operations $operations): Response
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:8192']])['code'];
        try {
            $result = $runner->run($code, $this instanceof Search ? $operations->catalog() : null, $operations->call(...));

            return Response::json(['result' => $result]);
        } catch (Throwable) {
            return Response::error('Program failed. Check the function, available operations, arguments, result size and limits. No proposals are confirmed by this tool.');
        }
    }
}
