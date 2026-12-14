<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A grid button's condition (json_config.when): saved when it reads, refused when it doesn't. */
class ActionConditionTest extends TestCase
{
    use RefreshDatabase;

    private Meta $grid;

    private Meta $form;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->grid = Meta::create(['code' => 'cond_grid', 'name' => 'Grid', 'type_id' => MetaType::where('code', 'datagrid')->value('id'), 'is_active' => true]);
        $this->form = Meta::create(['code' => 'cond_form', 'name' => 'Form', 'type_id' => MetaType::where('code', 'form')->value('id'), 'is_active' => true]);
    }

    public function test_a_button_keeps_a_condition_that_reads(): void
    {
        $id = $this->postJson("/api/metas/{$this->grid->id}/actions", [
            'action' => 'edit', 'label' => 'Edit receipt', 'form_meta_id' => $this->form->id,
            'json_config' => ['params' => ['id' => 'id'], 'when' => "type == 'in' and status_id != 3"],
        ])->assertCreated()->json('id');

        $this->assertSame("type == 'in' and status_id != 3", $this->getJson("/api/metas/{$this->grid->id}/actions")->json('0.json_config.when'));

        $this->putJson("/api/actions/{$id}", ['json_config' => ['params' => ['id' => 'id'], 'when' => null]])->assertOk();
    }

    public function test_a_condition_that_does_not_read_is_refused(): void
    {
        $this->postJson("/api/metas/{$this->grid->id}/actions", [
            'action' => 'edit', 'label' => 'Edit', 'form_meta_id' => $this->form->id,
            'json_config' => ['when' => 'type == (1'],
        ])->assertUnprocessable()->assertJsonValidationErrors('json_config.when');
    }

    public function test_a_button_keeps_where_its_form_opens_and_refuses_an_unknown_place(): void
    {
        $this->postJson("/api/metas/{$this->grid->id}/actions", [
            'action' => 'add', 'label' => 'Add', 'form_meta_id' => $this->form->id,
            'json_config' => ['open_in' => 'drawer'],
        ])->assertCreated()->assertJsonPath('json_config.open_in', 'drawer');

        $this->postJson("/api/metas/{$this->grid->id}/actions", [
            'action' => 'add', 'label' => 'Add', 'form_meta_id' => $this->form->id,
            'json_config' => ['open_in' => 'sideways'],
        ])->assertUnprocessable()->assertJsonValidationErrors('json_config.open_in');
    }

    public function test_a_button_keeps_its_class_and_refuses_an_unknown_one(): void
    {
        $this->postJson("/api/metas/{$this->grid->id}/actions", [
            'action' => 'add', 'label' => 'Add', 'form_meta_id' => $this->form->id,
            'json_config' => ['class' => 'success'],
        ])->assertCreated()->assertJsonPath('json_config.class', 'success');

        $this->postJson("/api/metas/{$this->grid->id}/actions", [
            'action' => 'add', 'label' => 'Add', 'form_meta_id' => $this->form->id,
            'json_config' => ['class' => 'sparkly'],
        ])->assertUnprocessable()->assertJsonValidationErrors('json_config.class');
    }
}
