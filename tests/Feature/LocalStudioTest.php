<?php

namespace Tests\Feature;

use App\Jobs\SyncLocalStudio;
use App\Models\LocalStudioGeneration as Run;
use App\Models\LocalStudioProject;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LocalStudioTest extends TestCase
{
    private string $url;

    private array $catalog;

    private string $hub = 'https://hub.test/api/video/relay';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['2014_10_12_000000_create_users_table', '2026_12_15_120000_create_local_studio', '2025_08_28_115943_create_upscale_tables'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        DB::statement('create table prompts (id integer, generation_type text, render_status integer, user_id integer)');
        $this->withoutVite();
        config(['local-studio.enabled' => true, 'local-studio.hub' => 'https://hub.test', 'local-studio.token' => 'token',
            'local-studio.folder' => '/renders/all/', 'local-studio.cdn' => 'https://cdn.test/', 'local-studio.replicate' => 'test', 'services.openrouter.key' => 'test']);
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $this->url = '/local-studio/'.$this->postJson('/local-studio', ['name' => 'Test'])->assertCreated()->json('id');
        $image = ['version' => 1, 'resolutions' => ['1K'], 'inputMP' => 4];
        $this->catalog = ['ratios' => ['1:1'], 'models' => ['edit' => ['edit' => true] + $image, 'text' => ['edit' => false] + $image],
            'videos' => ['movie' => ['version' => 1, 'supports_last_frame' => true, 'max_references' => 9,
                'parameters' => ['seconds' => ['type' => 'integer', 'min' => 5, 'max' => 15]]]]];
    }

    private function payload(): array
    {
        return ['request_id' => (string) Str::uuid(), 'engine' => 'text', 'version' => 1, 'parameters' => ['aspect_ratio' => '1:1', 'resolution' => '1K', 'enhancer' => 'off'],
            'prompts' => ['A', 'B', 'C', 'D'], 'references' => [], 'seed' => 42];
    }

    private function upload(): int
    {
        return $this->postJson($this->url.'/upload', ['image' => UploadedFile::fake()->image('in.png', 80, 40)])->assertCreated()->json('id');
    }

    public function test_thumbnail_is_lazy_private_and_counted_with_original(): void
    {
        $upload = UploadedFile::fake()->image('portrait.png', 900, 1200);
        $id = $this->postJson($this->url.'/upload', ['image' => $upload])->assertCreated()->json('id');
        $asset = LocalStudioProject::first()->assets()->findOrFail($id);
        $thumb = $asset->file().'.thumb-400.jpg';
        $this->assertFileDoesNotExist($thumb);
        $this->assertSame(filesize($asset->file()), $this->getJson($this->url.'/usage')->assertOk()->json('project_bytes'));
        $legacy = $asset->file().'.thumb-400.png';
        copy($asset->file(), $legacy);
        $route = $this->url.'/asset/'.$id.'/thumbnail?v=jpg';
        $this->get($route)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertFileDoesNotExist($legacy);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($thumb)[2]);
        $this->assertSame(IMAGETYPE_PNG, getimagesize($asset->file())[2]);
        $this->assertSame([400, 533], array_slice(getimagesize($thumb), 0, 2));
        touch($thumb, 1234567890);
        $this->get($route)->assertOk();
        clearstatcache();
        $this->assertSame(1234567890, filemtime($thumb));
        $this->assertSame([900, 1200], array_slice(getimagesize($asset->file()), 0, 2));
        $usage = $this->getJson($this->url.'/usage')->assertOk()->json();
        $this->assertSame(filesize($asset->file()) + filesize($thumb), $usage['project_bytes']);
        $this->assertGreaterThan(0, $usage['free_bytes']);
        $owner = auth()->user();
        $this->actingAs(User::factory()->create());
        $this->get($route)->assertNotFound();
        $this->getJson($this->url.'/usage')->assertNotFound();
        $this->actingAs($owner);
        $this->deleteJson($this->url.'/asset/'.$id)->assertNoContent();
        $this->assertFileDoesNotExist($thumb);
        $this->assertFileDoesNotExist($asset->file());
    }

    public function test_generated_names_and_safe_legacy_rename(): void
    {
        $project = LocalStudioProject::first();
        $project->update(['name' => 'Moon Garden']);
        $data = $this->payload();
        $data['engine'] = 'minimax_h3_image_t2i';
        $data['parameters']['aspect_ratio'] = '3:4';
        $this->catalog['models'][$data['engine']] = $this->catalog['models']['text'];
        $this->catalog['ratios'][] = '3:4';
        Http::fake([$this->hub.'/catalog' => Http::response($this->catalog)]);
        $this->postJson($this->url.'/generate', $data)->assertCreated();
        $files = app(\App\Services\LocalStudioFiles::class);
        $image = UploadedFile::fake()->image('test.png', 768, 1024);
        $stem = 'moon-garden-minimax-h3-t2i-1k-3x4';
        foreach (Run::orderBy('id')->get() as $i => $run) {
            $asset = $files->store($project, $image->getRealPath(), 'image', 'Test', $run);
            $this->assertSame($stem.($i ? '-'.$i : '').'.png', basename($asset->path));
        }
        $legacy = $project->folder().'/'.Str::uuid().'.png';
        Storage::disk('local')->move($asset->path, $legacy);
        $asset->update(['path' => $legacy]);
        $this->artisan('local-studio:rename-images')->assertSuccessful();
        $this->artisan('local-studio:rename-images')->assertSuccessful();
        $this->assertSame($stem.'-3.png', basename($asset->fresh()->path));
        $this->get($this->url.'/asset/'.$asset->id.'?download=1')->assertDownload($stem.'-3.png');
        $this->assertSame($image->getContent(), file_get_contents($asset->fresh()->file()));
    }

    public function test_projects_files_and_references_are_private(): void
    {
        $this->get('/local-studio?project=1')->assertOk()->assertSee('Project results');
        $id = $this->upload();
        $this->get('/local-studio')->assertOk()->assertSee('Recent projects');
        $this->get($this->url.'/asset/'.$id)->assertOk();
        $other = $this->postJson('/local-studio', ['name' => 'Other'])->json('id');
        Http::fake([$this->hub.'/catalog' => Http::response($this->catalog)]);
        $data = $this->payload();
        $data['references'] = [$id];
        $data['engine'] = 'edit';
        $this->postJson('/local-studio/'.$other.'/generate', $data)->assertUnprocessable();
        $this->actingAs(User::factory()->create());
        $this->getJson($this->url)->assertNotFound();
        $this->getJson($this->url.'/asset/'.$id)->assertNotFound();
        $this->deleteJson($this->url)->assertNotFound();
    }

    public function test_batch_replay_queue_upload_and_verified_download(): void
    {
        $id = $this->upload();
        $bytes = UploadedFile::fake()->image('out.png')->getContent();
        $hash = hash('sha256', $bytes);
        $cdn = 'https://cdn.test/renders/all/'.$hash.'.png';
        Http::fake([$this->hub.'/catalog' => Http::response($this->catalog), $this->hub => function ($request) {
            $this->assertStringContainsString('references[0]', $request->body());

            return Http::response(['id' => 'remote-001']);
        },
            $this->hub.'/remote-001' => Http::response(['status' => 'completed', 'output_sha256' => $hash, 'output_via_cloudfront' => true]),
            $cdn => Http::response($bytes)]);
        $data = $this->payload();
        $data['references'] = [$id];
        $this->postJson($this->url.'/generate', $data)->assertUnprocessable();
        $data['engine'] = 'edit';
        $this->postJson($this->url.'/generate', $data)->assertCreated();
        $this->postJson($this->url.'/generate', $data)->assertOk();
        $this->assertDatabaseCount('local_studio_queue', 4);
        $this->assertSame([42, 43, 44, 45], Run::orderBy('id')->pluck('seed')->all());
        $this->deleteJson($this->url.'/asset/'.$id)->assertConflict();
        $run = Run::first();
        $this->artisan('queue:work local-studio --once')->assertSuccessful();
        $this->assertSame('remote-001', $run->fresh()->remote_id);
        Http::assertSent(fn ($r) => $r->url() === $this->hub && $r->hasHeader('Authorization', 'Bearer token'));
        app()->call([new SyncLocalStudio($run->id), 'handle']);
        Http::assertSent(fn ($r) => $r->url() === $cdn && ! $r->hasHeader('Authorization'));
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame($bytes, file_get_contents($run->project->assets()->where('kind', 'image')->sole()->file()));
    }

    public function test_video_is_single_and_cancel_releases_slot(): void
    {
        Http::fake([$this->hub.'/catalog' => Http::response($this->catalog)]);
        $data = $this->payload();
        $data['engine'] = 'movie';
        $data['first'] = $this->upload();
        $data['parameters'] = ['seconds' => 5];
        $this->postJson($this->url.'/generate', $data)->assertUnprocessable();
        $data['prompts'] = ['Pan left'];
        $this->postJson($this->url.'/generate', $data)->assertCreated();
        $data['request_id'] = (string) Str::uuid();
        $this->postJson($this->url.'/generate', $data)->assertConflict();
        $this->postJson($this->url.'/run/1/cancel')->assertOk();
        app()->call([new SyncLocalStudio(1), 'handle']);
        $this->assertSame('cancelled', Run::first()->status);
        $this->postJson($this->url.'/generate', $data)->assertCreated();
    }

    public function test_video_frame_order_and_bad_download_resume_without_resubmission(): void
    {
        $bytes = pack('N', 24).'ftypisom'.str_repeat("\0", 32);
        $hash = hash('sha256', $bytes);
        $cdn = 'https://cdn.test/renders/all/'.$hash.'.mp4';
        $submitted = 0;
        Http::fake([
            $this->hub.'/catalog' => Http::response($this->catalog),
            $this->hub => function ($request) use (&$submitted) {
                $submitted++;
                $body = $request->body();
                $this->assertStringContainsString('name="first"', $body);
                $this->assertStringContainsString('name="last"', $body);
                $this->assertLessThan(strpos($body, 'references[1]'), strpos($body, 'references[0]'));

                return Http::response(['id' => 'movie-001']);
            },
            $this->hub.'/movie-001' => Http::response(['status' => 'completed', 'output_sha256' => $hash, 'output_via_cloudfront' => true]),
            $cdn => Http::sequence()->push('corrupt')->push($bytes),
        ]);
        $data = $this->payload();
        $data['engine'] = 'movie';
        $data['first'] = $this->upload();
        $data['last'] = $this->upload();
        $data['references'] = [$this->upload(), $this->upload()];
        $data['prompts'] = ['A rolling ocean'];
        $data['parameters'] = ['seconds' => 5];
        $this->postJson($this->url.'/generate', $data)->assertCreated();
        app()->call([new SyncLocalStudio(1), 'handle']);
        app()->call([new SyncLocalStudio(1, 9), 'handle']);
        $this->assertSame('paused', Run::first()->status);
        $this->assertDatabaseMissing('local_studio_assets', ['kind' => 'video']);
        $this->postJson($this->url.'/run/1/resume')->assertOk();
        app()->call([new SyncLocalStudio(1), 'handle']);
        $this->assertSame('completed', Run::first()->status);
        $this->assertSame(1, $submitted);
        $this->assertDatabaseHas('local_studio_assets', ['mime' => 'video/mp4']);
        $video = LocalStudioProject::first()->assets()->where('kind', 'video')->firstOrFail()->file();
        $this->assertSame($bytes, file_get_contents($video));
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0660, fileperms($video) & 0777);
            $this->assertSame(02770, fileperms(dirname($video)) & 02777);
        }
    }

    public function test_prompt_writer_and_gallery_settings(): void
    {
        $id = $this->upload();
        Storage::disk('local')->put('temp/openrouter_models.json', json_encode(['data' => [
            ['id' => 'other-latest', 'name' => 'Older model'],
            ['id' => 'vision', 'name' => 'Vision Latest', 'architecture' => ['input_modalities' => ['image']]],
            ['id' => 'chat', 'name' => 'Latest Chat'],
            ['id' => 'basic', 'name' => 'Basic (latest)'],
        ]]));
        $this->getJson('/local-studio/models')->assertOk()->assertJsonCount(3)
            ->assertJsonPath('0.id', 'basic')->assertJsonPath('1.id', 'chat')
            ->assertJsonPath('2.id', 'vision')->assertJsonPath('2.vision', true);
        Http::fake(['https://openrouter.ai/api/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{"prompts":["A","B"]}']]]]),
            'https://api.replicate.com/v1/models/test/model/predictions' => Http::response(['id' => 'pred']),
            'https://api.replicate.com/v1/predictions/pred' => Http::response(['status' => 'succeeded', 'output' => 'https://out.test/image']),
            'https://out.test/image' => Http::response(UploadedFile::fake()->image('out.png')->getContent())]);
        $this->postJson($this->url.'/prompts', ['model' => 'vision', 'instructions' => 'Vary lighting', 'references' => [$id], 'kind' => 'image', 'count' => 2])
            ->assertOk()->assertJsonPath('prompts.1', 'B');
        DB::table('upscale_models')->insert(['name' => 'Test', 'slug' => 'test', 'replicate_version_id' => 'test/model', 'image_input_key' => 'img', 'input_schema' => '{}', 'default_settings' => '{}']);
        DB::table('user_upscale_settings')->insert(['user_id' => auth()->id(), 'upscale_model_id' => 1, 'is_active' => true, 'settings' => '{"scale":3}']);
        LocalStudioProject::first()->assets()->update(['kind' => 'image']);
        $this->postJson($this->url.'/asset/'.$id.'/upscale')->assertCreated();
        $this->freezeTime();
        app()->call([new SyncLocalStudio(1), 'handle']);
        Http::assertSent(fn ($r) => isset($r['input']['img']) && $r['input']['scale'] === 3 && str_contains($r['input']['img'], 'signature='));
        $source = Http::recorded(fn ($r) => isset($r['input']['img']))->first()[0]['input']['img'];
        app()->call([new SyncLocalStudio(1), 'handle']);
        auth()->logout();
        $this->travel(86399)->seconds();
        foreach (['completed', 'failed', 'cancelled', 'paused', 'running', 'submitting', 'queued'] as $status) {
            Run::whereKey(1)->update(['status' => $status]);
            $this->get($source)->assertOk();
        }
        $this->get($source.'x')->assertForbidden();
        $this->travel(2)->seconds();
        $this->get($source)->assertForbidden();
        $this->travelBack();
        $this->assertDatabaseHas('local_studio_assets', ['kind' => 'upscaled']);
        $this->assertDatabaseCount('local_studio_assets', 2);
    }
}
