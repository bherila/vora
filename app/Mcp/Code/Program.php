<?php

namespace App\Mcp\Code;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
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
            $lock = Cache::lock('mcp-code:'.request()->user()->id, 60);
            if (! $lock->get()) {
                return Response::error('Another program is running. Retry after it finishes.');
            }
            try {
                $result = $runner->run($code, $this instanceof Search ? $operations->catalog() : null, $operations->call(...));
            } finally {
                $lock->release();
            }

            return Response::json(['result' => $result]);
        } catch (Throwable) {
            return Response::error('Program failed. Check the function, available operations, arguments, result size and limits. No proposals are confirmed by this tool.');
        }
    }
}
