<?php

namespace Tests\Feature;

use App\Helpers\ResponseHelper;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ServerErrorHandlingTest extends TestCase
{
    public function test_non_database_exceptions_hide_internal_details_even_when_app_debug_is_true(): void
    {
        config(['app.debug' => true]);

        Route::get('/api/v1/_test/trigger-type-error', function () {
            throw new \TypeError('Object of class App\\Enums\\LeaveType could not be converted to string');
        });

        Route::get('/api/v1/_test/trigger-server-error-helper', function () {
            return ResponseHelper::serverError(
                new \ValueError('Sensitive internal value error in SecretService.php')
            );
        });

        $res1 = $this->getJson('/api/v1/_test/trigger-type-error')->assertStatus(500);
        $res1->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Something went wrong. Please try again later.');
        $this->assertMatchesRegularExpression('/^ERR-[A-F0-9]{8}$/', (string) $res1->json('error_ref'));
        $body1 = $res1->getContent();
        $this->assertStringNotContainsString('LeaveType', $body1);
        $this->assertStringNotContainsString('TypeError', $body1);
        $this->assertStringNotContainsString('Internal Server Error', $body1);
        $this->assertStringNotContainsString('trace', strtolower($body1));

        $res2 = $this->getJson('/api/v1/_test/trigger-server-error-helper')->assertStatus(500);
        $res2->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Something went wrong. Please try again later.');
        $this->assertMatchesRegularExpression('/^ERR-[A-F0-9]{8}$/', (string) $res2->json('error_ref'));
        $body2 = $res2->getContent();
        $this->assertStringNotContainsString('SecretService', $body2);
        $this->assertStringNotContainsString('ValueError', $body2);
        $this->assertStringNotContainsString('Internal Server Error', $body2);
    }
}
