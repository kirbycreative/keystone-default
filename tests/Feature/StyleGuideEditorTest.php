<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Keystone\Admin\Services\SiteStyleGuide;
use Tests\TestCase;
class StyleGuideEditorTest extends TestCase {
 use RefreshDatabase;
 public function test_editor_uses_approved_brand_and_saves_site_overrides(): void {
  $user=User::factory()->create(['role'=>'owner','onboarded'=>true]);
  $user->onboardingState()->update(['generation_stage'=>'content_ready','generation_result'=>['style_guide'=>['variables'=>['root'=>['colors'=>['--color-primary'=>'#123456']]]]]]);
  \Illuminate\Support\Facades\View::share('errors', new \Illuminate\Support\ViewErrorBag());
  $this->withoutMiddleware()->actingAs($user)->get(route('keystone.admin.style-guide.edit'))->assertOk()->assertSee('data-site-style-guide-editor',false)->assertSee('#123456')->assertSee('Primary Site Styles');
  $service=app(SiteStyleGuide::class);
  $variables=$service->effective();
  $variables['root']['colors']['--color-primary']='#abcdef';
  $this->post(route('keystone.admin.style-guide.update'),['_method'=>'PUT','variables'=>$variables])->assertSessionHasNoErrors();
  $this->assertSame('#abcdef',$service->effective()['root']['colors']['--color-primary']);
  $this->assertStringContainsString('--color-primary:#abcdef',$service->css());
  $variables['root']['colors']['--color-primary']='red;display:none';
  $this->put(route('keystone.admin.style-guide.update'),['variables'=>$variables])->assertSessionHasErrors();
  $this->assertSame('#abcdef',$service->effective()['root']['colors']['--color-primary']);
 }
}
