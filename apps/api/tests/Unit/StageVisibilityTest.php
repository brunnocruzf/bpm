<?php

namespace Tests\Unit;

use App\Flow\StageVisibility;
use App\Models\User;
use Tests\TestCase;

/** ADR-0029: normalização, entrada do editor e a regra "Mostrar quando / Ocultar quando" da visibilidade da etapa. */
class StageVisibilityTest extends TestCase
{
    private const ANA = '11111111-1111-4111-8111-111111111111';

    private const BIA = '22222222-2222-4222-8222-222222222222';

    private function user(string $id, array $groups = []): User
    {
        $u = new User(['groups' => $groups]);
        $u->id = $id;

        return $u;
    }

    public function test_absent_or_empty_means_visible_to_everyone(): void
    {
        $this->assertNull(StageVisibility::normalize(null));
        $this->assertNull(StageVisibility::normalize([]));
        $this->assertNull(StageVisibility::normalize(['by' => 'desconhecido']));
        $this->assertSame([], StageVisibility::problems(null));
        $this->assertSame([], StageVisibility::problems([]));
    }

    public function test_people_keeps_only_valid_targets_and_the_chosen_mode(): void
    {
        $cfg = StageVisibility::normalize([
            'show' => false, 'by' => 'people',
            'users' => [strtoupper(self::ANA), 'nao-e-uuid', self::ANA], 'groups' => ['CQ', 'minusculo', 'CQ', 'FINANCEIRO'],
            'conjunction' => 'any', 'conditions' => [['component' => 'x', 'operator' => 'isEqual']],
        ]);

        $this->assertSame(['show' => false, 'by' => 'people', 'users' => [self::ANA], 'groups' => ['CQ', 'FINANCEIRO']], $cfg);
    }

    public function test_field_keeps_valid_conditions_and_caps_them_at_ten(): void
    {
        $rules = [['component' => 'valor', 'operator' => 'greaterThan', 'value' => 1000], ['component' => 'a b', 'operator' => 'isEqual', 'value' => 'x'], ['component' => 'valor', 'operator' => 'inventado']];
        for ($i = 0; $i < 12; $i++) {
            $rules[] = ['component' => "c$i", 'operator' => 'isNotEmpty'];
        }
        $cfg = StageVisibility::normalize(['by' => 'field', 'conjunction' => 'any', 'conditions' => $rules, 'users' => [self::ANA]]);

        $this->assertSame('field', $cfg['by']);
        $this->assertSame('any', $cfg['conjunction']);
        $this->assertTrue($cfg['show']);
        $this->assertCount(StageVisibility::MAX_CONDITIONS, $cfg['conditions']);
        $this->assertSame(['component' => 'valor', 'operator' => 'greaterThan', 'value' => 1000], $cfg['conditions'][0]);
        $this->assertArrayNotHasKey('users', $cfg);
    }

    public function test_editor_input_is_rejected_when_malformed(): void
    {
        $this->assertNotSame([], StageVisibility::problems('texto'));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'outro']));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'people', 'show' => 'sim']));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'people', 'users' => ['x']]));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'people', 'groups' => ['minusculo']]));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'people', 'groups' => array_fill(0, 21, 'CQ')]));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'field', 'conditions' => array_fill(0, 11, ['component' => 'a', 'operator' => 'isEmpty'])]));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'field', 'conditions' => [['component' => 'a', 'operator' => 'nada']]]));
        $this->assertNotSame([], StageVisibility::problems(['by' => 'field', 'conjunction' => 'xor']));
    }

    public function test_incomplete_draft_state_is_accepted_by_the_editor(): void
    {
        $this->assertSame([], StageVisibility::problems(['by' => 'people', 'users' => [], 'groups' => []]));
        $this->assertSame([], StageVisibility::problems(['by' => 'field', 'conditions' => []]));
        $this->assertTrue(StageVisibility::isIncomplete(StageVisibility::normalize(['by' => 'people'])));
        $this->assertTrue(StageVisibility::isIncomplete(StageVisibility::normalize(['by' => 'field'])));
    }

    public function test_people_show_when_lists_who_sees_and_hide_when_is_the_inverse(): void
    {
        $show = StageVisibility::normalize(['show' => true, 'by' => 'people', 'users' => [self::ANA], 'groups' => ['CQ']]);
        $hide = StageVisibility::normalize(['show' => false, 'by' => 'people', 'users' => [self::ANA], 'groups' => ['CQ']]);
        $ana = $this->user(self::ANA);
        $membro = $this->user(self::BIA, ['CQ', 'GEF']);
        $outro = $this->user(self::BIA, ['GEF']);

        $this->assertTrue(StageVisibility::allows($show, $ana, []));
        $this->assertTrue(StageVisibility::allows($show, $membro, []));
        $this->assertFalse(StageVisibility::allows($show, $outro, []));
        $this->assertFalse(StageVisibility::allows($hide, $ana, []));
        $this->assertFalse(StageVisibility::allows($hide, $membro, []));
        $this->assertTrue(StageVisibility::allows($hide, $outro, []));
    }

    public function test_field_rule_follows_the_instance_data_and_the_show_flag(): void
    {
        $show = StageVisibility::normalize(['show' => true, 'by' => 'field', 'conditions' => [['component' => 'valor', 'operator' => 'greaterThan', 'value' => 1000]]]);
        $hide = StageVisibility::normalize(['show' => false, 'by' => 'field', 'conditions' => [['component' => 'valor', 'operator' => 'greaterThan', 'value' => 1000]]]);
        $viewer = $this->user(self::ANA);

        $this->assertTrue(StageVisibility::allows($show, $viewer, ['valor' => 5000]));
        $this->assertFalse(StageVisibility::allows($show, $viewer, ['valor' => 10]));
        $this->assertFalse(StageVisibility::allows($show, $viewer, []), 'campo ainda não preenchido conta como vazio: a etapa fica oculta');
        $this->assertFalse(StageVisibility::allows($hide, $viewer, ['valor' => 5000]));
        $this->assertTrue(StageVisibility::allows($hide, $viewer, ['valor' => 10]));
        $this->assertTrue(StageVisibility::allows($hide, $viewer, []));
    }

    public function test_any_and_all_conjunctions(): void
    {
        $rules = [['component' => 'a', 'operator' => 'isEqual', 'value' => 'x'], ['component' => 'b', 'operator' => 'isEqual', 'value' => 'y']];
        $all = StageVisibility::normalize(['by' => 'field', 'conjunction' => 'all', 'conditions' => $rules]);
        $any = StageVisibility::normalize(['by' => 'field', 'conjunction' => 'any', 'conditions' => $rules]);
        $viewer = $this->user(self::ANA);

        $this->assertFalse(StageVisibility::allows($all, $viewer, ['a' => 'x', 'b' => 'z']));
        $this->assertTrue(StageVisibility::allows($any, $viewer, ['a' => 'x', 'b' => 'z']));
        $this->assertTrue(StageVisibility::allows($all, $viewer, ['a' => 'x', 'b' => 'y']));
    }

    public function test_a_rule_without_targets_restricts_nothing(): void
    {
        $viewer = $this->user(self::ANA);

        $this->assertTrue(StageVisibility::allows(StageVisibility::normalize(['by' => 'people']), $viewer, []));
        $this->assertTrue(StageVisibility::allows(StageVisibility::normalize(['by' => 'field', 'show' => true]), $viewer, []));
    }
}
