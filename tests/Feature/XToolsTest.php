<?php

use App\Mcp\Servers\XConnectorServer;
use App\Mcp\Tools\XCreatePostTool;
use App\Mcp\Tools\XDirectMessagesTool;
use App\Mcp\Tools\XListsTool;
use App\Mcp\Tools\XMeTool;
use App\Mcp\Tools\XReadFeedTool;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

it('asks for the missing argument instead of calling X with an empty id', function (string $tool, array $arguments, string $missing) {
    Http::fake();

    XConnectorServer::actingAs(connectedUser())
        ->tool($tool, $arguments)
        ->assertHasErrors();

    Http::assertNothingSent();
})->with([
    'read a post without an id' => [XReadFeedTool::class, ['view' => 'post'], 'post_id'],
    'search without a query' => [XReadFeedTool::class, ['view' => 'search'], 'query'],
    'delete a list without an id' => [XListsTool::class, ['action' => 'delete'], 'list_id'],
    'add a member without a list' => [XListsTool::class, ['action' => 'add_member', 'member_user_id' => '1'], 'list_id'],
    'create a list without a name' => [XListsTool::class, ['action' => 'create'], 'name'],
    'send a DM without a recipient' => [XDirectMessagesTool::class, ['action' => 'send', 'text' => 'hi'], 'participant_id'],
    'send a DM without text' => [XDirectMessagesTool::class, ['action' => 'send', 'participant_id' => '1'], 'text'],
]);

it('still calls X when the conditional arguments are present', function () {
    Http::fake(['*' => Http::response(['data' => ['id' => '123']])]);

    XConnectorServer::actingAs(connectedUser())
        ->tool(XReadFeedTool::class, ['view' => 'post', 'post_id' => '123'])
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/tweets/123'));
});

it('tells the model when X rate limited the request', function () {
    Http::fake(['*' => Http::response(['title' => 'Too Many Requests'], 429)]);

    XConnectorServer::actingAs(connectedUser())
        ->tool(XMeTool::class)
        ->assertHasErrors()
        ->assertSee('rate limit');
});

it('reports the X status code so the model can tell failures apart', function () {
    Http::fake(['*' => Http::response(['detail' => 'Post not found.'], 404)]);

    XConnectorServer::actingAs(connectedUser())
        ->tool(XReadFeedTool::class, ['view' => 'post', 'post_id' => '123'])
        ->assertHasErrors()
        ->assertSee('X API error 404');
});

it('retries a dropped read but never replays a write', function () {
    $attempts = ['GET' => 0, 'POST' => 0];

    Http::fake(function ($request) use (&$attempts) {
        $attempts[$request->method()]++;

        throw new ConnectionException('Connection reset.');
    });

    $user = connectedUser();

    XConnectorServer::actingAs($user)->tool(XReadFeedTool::class, ['view' => 'home']);
    XConnectorServer::actingAs($user)->tool(XCreatePostTool::class, ['text' => 'hello']);

    expect($attempts['GET'])->toBe(2)
        ->and($attempts['POST'])->toBe(1);
});

it('passes an opaque continuation token to the next page of feed results', function (string $view, string $path, array $arguments) {
    Http::preventStrayRequests();
    Http::fake(['*/'.$path.'*' => Http::response(['data' => [['id' => '123']], 'meta' => ['next_token' => 'next-page-token']])]);

    XConnectorServer::actingAs(connectedUser(['x_id' => '123']))
        ->tool(XReadFeedTool::class, ['view' => $view, 'pagination_token' => 'previous-page-token', ...$arguments])
        ->assertHasNoErrors()
        ->assertSee('next-page-token');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/'.$path.'?')
        && str_contains($request->url(), 'pagination_token=previous-page-token'));
})->with([
    'home' => ['home', 'users/123/timelines/reverse_chronological', []],
    'mentions' => ['mentions', 'users/123/mentions', []],
    'recent search' => ['search', 'tweets/search/recent', ['query' => 'from:example']],
]);

it('requests at least ten posts for recent search', function () {
    Http::preventStrayRequests();
    Http::fake(['*/tweets/search/recent*' => Http::response(['data' => []])]);

    XConnectorServer::actingAs(connectedUser(['x_id' => '123']))
        ->tool(XReadFeedTool::class, ['view' => 'search', 'query' => 'from:example', 'max_results' => 5])
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/tweets/search/recent?')
        && preg_match('/[?&]max_results=10(?:&|$)/', $request->url()) === 1);
});

it('passes an opaque continuation token when listing direct messages', function () {
    Http::preventStrayRequests();
    Http::fake(['*/dm_events*' => Http::response(['data' => [], 'meta' => ['next_token' => 'next-dm-page']])]);

    XConnectorServer::actingAs(connectedUser())
        ->tool(XDirectMessagesTool::class, ['action' => 'list', 'pagination_token' => 'previous-dm-page'])
        ->assertHasNoErrors()
        ->assertSee('next-dm-page');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/dm_events?')
        && str_contains($request->url(), 'pagination_token=previous-dm-page'));
});
