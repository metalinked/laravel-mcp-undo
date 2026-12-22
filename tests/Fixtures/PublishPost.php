<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Metalinked\McpUndo\Mcp\Concerns\RecordsChanges;

#[Name('publish_post')]
class PublishPost extends Tool
{
    use RecordsChanges;

    public function handle(Request $request): Response
    {
        $post = Post::findOrFail($request->get('id'));

        $this->recordChanges($request, fn ($changes) => $changes->update($post, ['status' => 'published']));

        return Response::text('ok');
    }
}
