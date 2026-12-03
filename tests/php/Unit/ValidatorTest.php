<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\I18n;
use App\Core\ValidationException;
use App\Core\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        I18n::setCurrent(new I18n(dirname(__DIR__, 3) . '/lang'));
    }

    public function testCastsAndTrimsValidData(): void
    {
        $data = Validator::validate(
            ['code' => '  CH-01 ', 'hour_meter' => '1500', 'unit_cost' => '12,5', 'active' => 'on', 'due' => '2026-10-01', 'at' => '2026-10-01T08:30'],
            ['code' => 'required|string|max:30', 'hour_meter' => 'int|min:0', 'unit_cost' => 'numeric', 'active' => 'bool', 'due' => 'date', 'at' => 'datetime', 'notes' => 'string']
        );

        self::assertSame(['code' => 'CH-01', 'hour_meter' => 1500, 'unit_cost' => 12.5, 'active' => true, 'due' => '2026-10-01', 'at' => '2026-10-01 08:30:00', 'notes' => null], $data);
    }

    public function testCollectsTranslatedErrorsPerField(): void
    {
        try {
            Validator::validate(
                ['tag' => '', 'hour_meter' => '12a', 'status' => 'broken', 'email' => 'nope', 'due' => '2026-02-30', 'name' => str_repeat('x', 11)],
                ['tag' => 'required', 'hour_meter' => 'int', 'status' => 'in:available,breakdown', 'email' => 'email', 'due' => 'date', 'name' => 'max:10']
            );
            self::fail('ValidationException attendue');
        } catch (ValidationException $e) {
            self::assertSame(['tag', 'hour_meter', 'status', 'email', 'due', 'name'], array_keys($e->errors));
            self::assertSame('Le champ « tag » est obligatoire.', $e->errors['tag'], 'Sans libellé fields.*, le nom du champ est affiché');
            self::assertSame('Le champ « E-mail » doit être une adresse e-mail valide.', $e->errors['email']);
            self::assertStringContainsString('10', $e->errors['name']);
        }
    }

    public function testNumericBounds(): void
    {
        $this->expectException(ValidationException::class);
        Validator::validate(['quantity' => '-1'], ['quantity' => 'numeric|min:0']);
    }

    public function testRejectsArraysWhereScalarsAreExpected(): void
    {
        $this->expectException(ValidationException::class);
        Validator::validate(['status' => ['available']], ['status' => 'in:available']);
    }

    public function testFailBuildsFieldError(): void
    {
        $e = Validator::fail('email', 'unique');
        self::assertSame(['email' => 'Cette valeur de « E-mail » est déjà utilisée.'], $e->errors);
    }
}
