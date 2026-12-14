<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VectorProject;
use App\Services\VectorEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VectorStudioTest extends TestCase
{
    private $project;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.'.config('database.default').'.database'));
        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require database_path('migrations/2026_12_14_000000_create_vector_studio_tables.php'))->up();
        (require database_path('migrations/2026_12_14_000001_add_call_usage_to_vector_runs.php'))->up();
        (require database_path('migrations/2026_12_14_000002_add_script_review_to_vector_runs.php'))->up();
        (require database_path('migrations/2026_12_14_000003_move_vector_sources_to_files.php'))->up();
        Storage::fake('s3');
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.openrouter.key' => 'test']);
        $this->actingAs(User::factory()->create());
        config(['vector.runner_users' => [auth()->id()]]);
        $this->postJson('/vector', ['name' => 'Studio'])->assertCreated();
        $this->project = VectorProject::firstOrFail();
        $this->url = '/vector/'.$this->project->id;
    }

    private function workWithApprovals(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->artisan('vector:work --once')->assertSuccessful();
            $run = $this->project->runs()->where('status', 'review')->first();
            if (! $run) {
                return;
            }
            $this->postJson($this->url.'/runs/'.$run->id.'/review', ['decision' => 'approve', 'digest' => $run->reviewDigest()])->assertOk();
        }
        $this->fail('Too many review cycles');
    }

    public function test_stdout_drawing_renders_without_review(): void
    {
        $code = <<<'PYTHON'
import sys, random, math
from xml.sax.saxutils import quoteattr
random.seed(8)
shapes=[]
for i in range(3):
    shapes.append(f'<circle cx="{i*30+12}" cy="24" r="{math.ceil(random.uniform(2,6))}" fill={quoteattr("#aaff00")}/>')
sys.stdout.write('<svg viewBox="0 0 120 120">'+''.join(shapes)+'</svg>')
PYTHON;
        Http::fakeSequence()->push($this->answer($this->art()))->push($this->answer($code));
        foreach ([[], ['base_id' => 1]] as $i => $base) {
            $this->postJson($this->url.'/run', $base + $this->payload())->assertStatus(202);
            $this->artisan('vector:work --once')->assertSuccessful();
            $this->getJson($this->url)->assertJsonPath("runs.$i.status", 'complete')
                ->assertJsonCount(1, "runs.$i.versions")->assertJsonMissingPath("runs.$i.review");
        }
        $this->getJson($this->url.'/version/2')->assertJsonCount(3, 'scene.layers');
        Http::assertSentCount(2);
    }

    public function test_uncertain_programs_stop_before_execution(): void
    {
        $examples = [
            "open('ref1.jpg','rb').read()",
            "from pathlib import Path\nPath('example.txt').read_text()",
            'import socket',
            'import subprocess',
            "getattr(str,'upper')",
            "exec('print(1)')",
            "print('data', file=open('example.txt','w'))",
            'import os as operating_system',
            "def read_file():\n    return open('ref1.jpg')",
        ];
        $answers = Http::fakeSequence();
        foreach ($examples as $sample) {
            $answers->push($this->answer($sample."\n".$this->art()));
        }
        foreach ($examples as $i => $sample) {
            $this->postJson($this->url.'/run', $this->payload())->assertStatus(202);
            $this->artisan('vector:work --once')->assertSuccessful();
            $run = $this->getJson($this->url)->assertJsonPath("runs.$i.status", 'review')->json("runs.$i");
            $this->postJson($this->url.'/runs/'.$run['id'].'/review', ['decision' => 'reject', 'digest' => $run['review']['digest']])->assertOk();
        }
        Http::assertSentCount(count($examples));
        $this->assertSame(0, $this->project->versions()->count());
    }

    public function test_review_is_bound_to_exact_script_owner_and_call(): void
    {
        $first = "with open('ref1.jpg','rb') as f:\n    assert f.read(1)\n".$this->art();
        $second = "import pathlib\n".$this->art(160);
        Http::fakeSequence()->push($this->answer($first))->push($this->answer($second));
        $this->post($this->url.'/run', $this->payload() + ['images' => [UploadedFile::fake()->image('ref.jpg', 32, 32)]])->assertStatus(202);
        $this->artisan('vector:work --once')->assertSuccessful();
        $this->artisan('vector:work --once')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(0, $this->project->versions()->count());
        $this->postJson($this->url.'/clean')->assertStatus(409);
        $run = $this->getJson($this->url)->assertJsonPath('runs.0.status', 'review')
            ->assertJsonPath('runs.0.review.code', $first)->json('runs.0');
        $path = $this->url.'/runs/'.$run['id'].'/review';
        $approval = ['digest' => $run['review']['digest'], 'decision' => 'approve'];
        $this->postJson($path, ['digest' => str_repeat('0', 64)] + $approval)->assertStatus(409);
        $owner = auth()->user();
        $this->actingAs(User::factory()->create())->postJson($path, $approval)->assertNotFound();
        $this->actingAs($owner);
        config(['vector.runner_users' => []]);
        $this->postJson($path, $approval)->assertForbidden();
        config(['vector.runner_users' => [$owner->id]]);
        $this->postJson($path, $approval)->assertOk();
        $this->postJson($path, $approval)->assertStatus(409);
        $this->artisan('vector:work --once')->assertSuccessful();
        $this->postJson($path, $approval)->assertStatus(409);
        Http::assertSentCount(1);
        $this->postJson($this->url.'/run', ['base_id' => 1] + $this->payload())->assertStatus(202);
        $this->artisan('vector:work --once')->assertSuccessful();
        $path = $this->url.'/runs/2/review';
        $digest = $this->getJson($this->url)->assertJsonPath('runs.1.review.code', $second)->json('runs.1.review.digest');
        $this->postJson($path, ['decision' => 'reject', 'digest' => $digest])->assertOk();
        $this->artisan('vector:work --once')->assertSuccessful();
        $this->assertSame(1, $this->project->versions()->count());
        $this->assertFalse($this->project->busy());
        $this->assertNull($this->project->runs()->first()->pending_file);
    }

    private function payload(): array
    {
        return ['prompt' => 'Draw the sky', 'model' => 'openai/gpt-6.3-astra', 'effort' => 'low'];
    }

    private function art(int $x = 0): string
    {
        return "x = $x\n".<<<'PYTHON'
import math
def disc(cx):
    return f'<circle id="sun" cx="{cx}" cy="120" r="50" fill="#ffffff"/>'
print('<svg viewBox="0 0 320 240"><rect id="sky" width="320" height="240" fill="#123456"/>')
if x:
    print(disc(x))
print('</svg>')
PYTHON;
    }

    private function answer($code)
    {
        return ['choices' => [['message' => ['content' => $code]]]];
    }

    public function test_render_review_edit_clean_and_download(): void
    {
        Http::fakeSequence()->push($this->answer($this->art()))
            ->push($this->answer($this->art(160)))
            ->push($this->answer($this->art(170)));
        $this->post($this->url.'/run', $this->payload() + ['images' => [UploadedFile::fake()->image('ref.png', 32, 32)]])->assertStatus(202);
        $this->postJson($this->url.'/clean')->assertStatus(409);
        $this->workWithApprovals();
        $this->getJson($this->url)->assertJsonPath('runs.0.status', 'complete')->assertJsonCount(1, 'runs.0.versions')->assertJsonPath('runs.0.budget', 1);
        Http::assertSentCount(1);
        $this->postJson($this->url.'/run', ['prompt' => 'Add the sun', 'base_id' => 1] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $scene = $this->getJson($this->url.'/version/2')->assertOk()->json('scene');
        $scene['layers'][0]['fill'] = '#222233';
        $this->postJson($this->url.'/edit', ['base_id' => 2, 'scene' => $scene])->assertOk();
        $this->postJson($this->url.'/run', ['model' => 'openai/gpt-6.2-sol', 'base_id' => 3, 'effort' => 'medium'] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        Http::assertSentCount(3);
        $this->assertStringContainsString($this->art(), Http::recorded()[1][0]['messages'][1]['content'][0]['text']);
        $this->assertStringContainsString('#222233', Http::recorded()[2][0]['messages'][1]['content'][0]['text']);

        $this->get($this->url.'/file/4/py')->assertDownload('studio-3.py')->assertContent($this->art(170));
        Http::assertSent(fn ($r) => $r['model'] === 'openai/gpt-6.2-sol' && count($r['messages'][1]['content']) === 4);
        $this->assertCount(4, $this->project->versions()->get());
        $this->postJson($this->url.'/clean')->assertOk();
        $this->assertEmpty(Storage::disk('local')->allFiles());
        foreach (['svg', 'eps', 'png', 'proof', 'py', 'scene'] as $type) {
            $this->get($this->url.'/file/4/'.$type)->assertOk();
        }
        $response = $this->get($this->url.'/archive')->assertDownload();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->getFile()->getPathname()));
        $this->assertSame(20, $zip->numFiles);
        $this->assertStringStartsWith('%!PS-Adobe', $zip->getFromName('studio-3.eps'));
        $this->assertStringStartsWith('<svg', $zip->getFromName('studio.svg'));
        $this->assertStringStartsWith("\x89PNG", $zip->getFromName('studio-2.png'));
        $zip->close();
        $this->get($this->url.'/image/1/0')->assertOk();
    }

    public function test_file_version_names_and_cloud_only_branch(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('vector_versions', 'scene'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('vector_versions', 'program'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('vector_runs', 'pending_program'));
        $this->project->update(['name' => 'A Walk / Down Main Street!']);
        Http::fakeSequence()->push($this->answer($this->art()))->push($this->answer($this->art(123)));
        $this->postJson($this->url.'/run', ['budget' => 1] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $key = $this->project->folder().'/a-walk-down-main-street';
        Storage::disk('local')->assertExists([$key.'.py', $key.'.scene.json', $key.'.eps']);
        $this->postJson($this->url.'/clean')->assertOk();
        $this->getJson($this->url.'/version/1')->assertJsonPath('scene.width', 320);
        $this->postJson($this->url.'/run', ['budget' => 1, 'base_id' => 1] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $this->assertStringContainsString($this->art(), Http::recorded()[1][0]['messages'][1]['content'][0]['text']);
        $this->assertSame($this->art(), Storage::disk('s3')->get($key.'.py'));
        $this->assertSame($this->art(123), Storage::disk('local')->get($key.'-1.py'));
        $this->get($this->url.'/file/2/eps')->assertDownload('a-walk-down-main-street-1.eps');
    }

    public function test_cost_includes_byok_and_standard_prompts_and_preserves_unknowns(): void
    {
        Http::fakeSequence()
            ->push($this->answer($this->art()) + ['usage' => [
                'prompt_tokens' => 1000, 'completion_tokens' => 1220, 'cost' => 0, 'is_byok' => true, 'cost_details' => ['upstream_inference_cost' => 0.133804]]])
            ->push($this->answer($this->art(160)) + ['usage' => [
                'prompt_tokens' => 2000, 'completion_tokens' => 0, 'cost' => 0.14664276, 'is_byok' => false, 'cost_details' => ['upstream_inference_cost' => 0.148124]]])
            ->push($this->answer($this->art(160)) + ['usage' => ['cost' => 0, 'is_byok' => false]]);
        $this->postJson($this->url.'/run', $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $this->postJson($this->url.'/run', ['base_id' => 1] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $this->getJson($this->url)->assertJsonPath('runs.0.call_costs', [0.133804])
            ->assertJsonPath('runs.1.call_costs', [0.14664276])
            ->assertJsonPath('runs.0.call_tokens', [['input' => 1000, 'output' => 1220]])
            ->assertJsonPath('runs.1.call_tokens', [['input' => 2000, 'output' => 0]])
            ->assertJsonPath('cost.usd', 0.28044676)->assertJsonPath('cost.partial', false)
            ->assertJsonMissingPath('runs.0.call_usage');
        $this->postJson($this->url.'/run', ['base_id' => 1, 'budget' => 1] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $this->project->runs()->create($this->payload() + ['budget' => 1, 'calls' => 1, 'status' => 'complete']);
        $this->getJson($this->url)->assertJsonPath('runs.2.cost.usd', 0)
            ->assertJsonPath('runs.3.call_tokens', [['input' => null, 'output' => null]])
            ->assertJsonPath('runs.3.cost.usd', null)->assertJsonPath('cost.usd', 0.28044676)
            ->assertJsonPath('cost.partial', true);
    }

    public function test_recent_projects_are_scoped_and_limited(): void
    {
        $this->travelTo(now()->startOfSecond());
        $ids = [];
        for ($i = 1; $i <= 9; $i++) {
            $ids[] = VectorProject::create(['name' => "Project $i", 'user_id' => auth()->id()])->id;
        }
        VectorProject::create(['name' => 'Private', 'user_id' => User::factory()->create()->id]);
        $data = app(\App\Http\Controllers\VectorController::class)->index()->getData();
        $this->assertCount(10, $data['projects']);
        $this->assertSame(array_slice(array_reverse($ids), 0, 8), $data['recent']->modelKeys());
    }

    public function test_missing_backup_blocks_cleanup(): void
    {
        $scene = app(VectorEngine::class)->execute($this->art())['scene'];
        $this->postJson($this->url.'/edit', compact('scene'))->assertOk();
        Storage::disk('s3')->delete($this->project->versions()->first()->files['eps']['key']);
        $this->postJson($this->url.'/clean')->assertStatus(503);
        $this->assertCount(6, Storage::disk('local')->allFiles());
    }

    public function test_real_script_with_references_and_repair(): void
    {
        $script = <<<'PYTHON'
from PIL import Image
import numpy as np
import svgwrite, os
assert not os.getenv('AWS_ACCESS_KEY_ID')
assert not os.path.exists('/var/www')
im = Image.open('ref1.jpg')
drawing = svgwrite.Drawing(size=(128,128))
for i in np.arange(3):
    drawing.add(drawing.circle(center=(int(i)*32,im.height),r=8,fill="#ffaa00"))
print(drawing.tostring())
PYTHON;
        Http::fakeSequence()->push($this->answer('raise ValueError("fix geometry")'))->push($this->answer($script));
        $this->post($this->url.'/run', $this->payload() + ['images' => [UploadedFile::fake()->image('ref.jpg', 32, 32)]])->assertStatus(202);
        $this->workWithApprovals();
        Http::assertSentCount(1);
        $this->getJson($this->url)->assertJsonPath('runs.0.status', 'failed');
        $this->postJson($this->url.'/run', ['prompt' => 'Fix the error'] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        Http::assertSentCount(2);
        $this->assertStringContainsString('fix geometry', Http::recorded()[1][0]['messages'][1]['content'][0]['text']);
        $this->getJson($this->url)->assertJsonPath('runs.1.status', 'complete');
        $this->getJson($this->url.'/version/1')->assertJsonCount(3, 'scene.layers');
    }

    public function test_script_export_and_untrusted_markup(): void
    {
        $engine = app(VectorEngine::class);
        $result = $engine->execute(<<<'PYTHON'
print("""<svg viewBox="0 0 160 120">
<defs><linearGradient id="dawn" gradientUnits="userSpaceOnUse" x1="0" y1="0" x2="0" y2="80">
<stop offset="0" stop-color="#FF8888"/><stop offset="1" stop-color="#eeCC22"/>
</linearGradient></defs>
<g transform="translate(10 20)"><path id="sky" d="M0 0H100V80H0Z" fill="url(#dawn)"/></g>
</svg>""")
PYTHON);
        $this->assertStringContainsString('/ShadingType 2', $result['eps']);
        $this->assertEquals([10, 20, 10, 100, '#FF8888', '#eeCC22'], $result['scene']['layers'][0]['fill']);
        $manual = $engine->render($result['scene']);
        $this->assertSame($manual['png'], $engine->execute($manual['program'])['png']);
        $this->expectException(\InvalidArgumentException::class);
        $engine->execute(<<<'PYTHON'
print('<svg viewBox="0 0 160 120"><script>alert(1)</script></svg>')
PYTHON);
    }

    public function test_dense_geometry_survives_render_and_editor_save(): void
    {
        $result = app(VectorEngine::class)->execute(<<<'PYTHON'
print('<svg viewBox="0 0 128 128"><g transform="translate(1 2) scale(1.37)">')
dot = 'M8 8a1 1 0 1 0 2 0a1 1 0 1 0 -2 0Z'
print('<path id="dots" d="'+dot*400+'"/></g>')
for i in range(6):
    print('<path d="M1 1' + 'L10.125 10.125L11.25 11.25'*3700 + 'Z"/>')
print('</svg>')
PYTHON);
        $scene = $result['scene'];
        $this->assertSame(1.37, $scene['layers'][0]['scale']);
        $this->assertStringContainsString('a1 1', $scene['layers'][0]['d']);
        $this->assertGreaterThan(450000, strlen(json_encode($scene)));
        $this->postJson($this->url.'/edit', compact('scene'))->assertOk();
        $this->getJson($this->url.'/version/1')->assertJsonCount(7, 'scene.layers');
        $scene['layers'][0]['d'] = 'M0 0'.str_repeat('L1 1', 62500);
        $this->postJson($this->url.'/edit', compact('scene'))->assertUnprocessable()
            ->assertJsonPath('message', 'Layer dots has 250,004 path characters (limit 250,000)');
    }

    public function test_code_and_call_limits(): void
    {
        Http::fake(['*' => Http::response($this->answer('import os'))]);
        $this->postJson($this->url.'/run', ['budget' => 2] + $this->payload())->assertUnprocessable();
        $this->postJson($this->url.'/run', ['model' => 'other'] + $this->payload())->assertUnprocessable();
        $this->postJson($this->url.'/run', $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        Http::assertSentCount(1);
        $this->assertSame(0, $this->project->versions()->count());
        $this->getJson($this->url)->assertJsonPath('runs.0.status', 'failed');
    }

    public function test_private_call_files_include_payload_preview_and_unparsed_reply(): void
    {
        $reply = $this->answer("```python\n".$this->art()."\n```") + ['id' => 'gen-1', 'usage' => ['cost' => 0.015]];
        Http::fakeSequence()->push($reply)->push($this->answer($this->art(160)));
        $this->post($this->url.'/run', $this->payload() + ['images' => [UploadedFile::fake()->image('a.jpg', 40, 40)]])->assertStatus(202);
        $this->workWithApprovals();
        $this->postJson($this->url.'/run', ['base_id' => 1] + $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $folder = $this->project->folder().'/llm';
        $local = Storage::disk('local');
        $this->assertCount(4, $local->files($folder));
        $this->assertEmpty(Storage::disk('s3')->files($folder));
        foreach ([1, 2] as $i) {
            $prefix = $folder.'/studio-run-'.$i.'-call-1';
            $request = json_decode($local->get($prefix.'.request.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(1, $request['call']);
            $this->assertEquals(Http::recorded()[$i - 1][0]->data(), $request['body']);
            $this->assertArrayNotHasKey('headers', $request);
            $response = json_decode($local->get($prefix.'.response.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(200, $response['status']);
            $this->assertSame($i === 1 ? $reply : $this->answer($this->art(160)), $response['body']);
        }
        $this->postJson($this->url.'/clean')->assertOk();
        $this->assertEmpty($local->files($folder));
    }

    public function test_transport_failure_is_logged_without_the_key(): void
    {
        config(['services.openrouter.key' => 'secret-token-example']);
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection timeout secret-token-example');
        });
        $this->postJson($this->url.'/run', $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        $prefix = $this->project->folder().'/llm/studio-run-1-call-1.';
        $response = Storage::disk('local')->get($prefix.'response.json');
        $this->assertStringContainsString('Connection timeout [REDACTED]', $response);
        $this->assertStringNotContainsString('secret-token-example', $response.Storage::disk('local')->get($prefix.'request.json'));

    }

    public function test_limit_is_reported_without_leaking_provider_data(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Key limit exceeded (total limit). Private details']], 403)]);
        $this->postJson($this->url.'/run', $this->payload())->assertStatus(202);
        $this->workWithApprovals();
        Http::assertSentCount(1);
        $log = Storage::disk('local')->get($this->project->folder().'/llm/studio-run-1-call-1.response.json');
        $this->assertSame(403, json_decode($log, true)['status']);
        $this->assertStringContainsString('Private details', $log);
        $this->getJson($this->url)->assertSee('spending limit')->assertDontSee('Private details');
    }

    public function test_cross_account_isolation(): void
    {
        $this->actingAs(User::factory()->create());
        $this->getJson($this->url)->assertNotFound();
        $this->postJson($this->url.'/clean')->assertNotFound();
        $this->postJson($this->url.'/run', $this->payload())->assertNotFound();
    }
}
