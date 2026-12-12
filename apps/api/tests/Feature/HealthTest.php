<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Versão da release (Versionamento Semântico; ADR-0023) exposta pela API. */
class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_release_version(): void
    {
        config(['bpm.version' => '0.3.0']);

        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'UP', 'version' => '0.3.0']);
    }

    public function test_health_reports_dev_outside_a_release_build(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('version', 'dev');
    }

    public function test_openapi_is_served_with_the_release_version(): void
    {
        config(['bpm.version' => '0.3.0+ims.24f9e74']);

        $yaml = (string) $this->get('/api/v1/openapi.yaml')->assertOk()->assertHeader('Content-Type', 'application/yaml; charset=UTF-8')->getContent();

        $this->assertMatchesRegularExpression('/^info:\R(?:[ \t]+.*\R)*?  version: 0\.3\.0\+ims\.24f9e74$/m', $yaml);
        // só o info.version muda: o resto do contrato segue igual ao arquivo
        $file = (string) file_get_contents(base_path('openapi.yaml'));
        $this->assertSame(preg_replace('/^  version: .*$/m', '', $file, 1), preg_replace('/^  version: .*$/m', '', $yaml, 1));
    }

    public function test_openapi_keeps_the_file_version_outside_a_release_build(): void
    {
        $this->assertSame((string) file_get_contents(base_path('openapi.yaml')), $this->get('/api/v1/openapi.yaml')->assertOk()->getContent());
    }
}
