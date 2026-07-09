<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('authenticated users can create, list, reply to, and update tickets', function () {
    $registerResponse = $this->postJson('/api/register', [
        'name' => 'Test User',
        'email' => 'ticket.user@example.com',
        'password' => 'password123',
    ]);

    $registerResponse
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.role.slug', 'user')
        ->assertJsonPath('data.token_type', 'Bearer');

    $token = $registerResponse->json('data.token');

    $createResponse = $this->withToken($token)->postJson('/api/tickets', [
        'title' => 'Login issue',
        'description' => 'Cannot login with valid credentials.',
    ]);

    $createResponse
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.ticket.status', 'open');

    $ticketId = $createResponse->json('data.ticket.id');

    $this->withToken($token)
        ->getJson('/api/tickets?search=Login&status=open&per_page=10')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.pagination.total', 1)
        ->assertJsonPath('data.tickets.0.id', $ticketId);

    $this->withToken($token)
        ->postJson("/api/tickets/{$ticketId}/reply", [
            'message' => 'Please check the login service.',
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.reply.message', 'Please check the login service.');

    $this->withToken($token)
        ->postJson("/api/tickets/{$ticketId}/reply", [
            'message' => 'Second reply.',
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.reply.message', 'Second reply.');

    $ticketDetailResponse = $this->withToken($token)
        ->getJson("/api/tickets/{$ticketId}")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.ticket.replies_count', 2);

    expect($ticketDetailResponse->json('data.ticket.replies'))->toBeNull();

    $this->withToken($token)
        ->getJson("/api/tickets/{$ticketId}/replies?per_page=1")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.pagination.total', 2)
        ->assertJsonPath('data.pagination.last_page', 2)
        ->assertJsonPath('data.replies.0.message', 'Second reply.');

    $this->withToken($token)
        ->patchJson("/api/tickets/{$ticketId}/status", [
            'status' => 'pending',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.ticket.status', 'pending');
});

test('validation errors use the api response format', function () {
    $this->postJson('/api/register', [])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Validation failed.')
        ->assertJsonStructure([
            'data',
            'errors' => [
                'name',
                'email',
                'password',
            ],
        ]);
});

test('users can logout and invalidate current sanctum token', function () {
    $registerResponse = $this->postJson('/api/register', [
        'name' => 'Logout User',
        'email' => 'logout.user@example.com',
        'password' => 'password123',
    ]);

    $token = $registerResponse->json('data.token');

    $this->withToken($token)
        ->postJson('/api/logout')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Logged out successfully.');

    $this->assertDatabaseCount('personal_access_tokens', 0);

    $this->withToken($token)
        ->getJson('/api/tickets')
        ->assertUnauthorized()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Unauthenticated.');
});

test('missing sanctum token returns api error response', function () {
    $this->get('/api/tickets')
        ->assertUnauthorized()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Unauthenticated.')
        ->assertJsonPath('data', [])
        ->assertJsonPath('errors', []);
});
