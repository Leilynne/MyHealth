<?php

namespace App\Tests\Functional;

final class MedicationScheduleTest extends ApiTestCase
{
    public function testMultipleMedicinesAndIndividualDeletion(): void
    {
        $this->authenticateUsers();
        $firstId = $this->medicine('First medicine', 'First description');
        $secondId = $this->medicine('Second medicine', 'Second description');
        $first = $this->request('POST', '/api/medication-schedule', 201, ['timeOfDay' => 'morning', 'medicineId' => $firstId], $this->token);
        $second = $this->request('POST', '/api/medication-schedule', 201, ['timeOfDay' => 'morning', 'medicineId' => $secondId], $this->token);
        $noon = $this->request('POST', '/api/medication-schedule', 201, ['timeOfDay' => 'noon', 'medicineId' => $firstId], $this->token);
        $evening = $this->request('POST', '/api/medication-schedule', 201, ['timeOfDay' => 'evening', 'medicineId' => $secondId], $this->token);
        self::assertNotSame($first['medicationScheduleId'], $second['medicationScheduleId']);
        self::assertSame('First description', $first['medicineDescription']);
        self::assertSame('Second medicine', $second['medicineName']);
        $all = $this->request('GET', '/api/medication-schedule', 200, token: $this->token);
        self::assertSame(4, $all['totalItems']);
        self::assertCount(2, array_filter($all['member'], static fn (array $entry): bool => 'morning' === $entry['timeOfDay']));
        self::assertSame([], $this->request('GET', '/api/medication-schedule', 200, token: $this->second['token'])['member']);
        $path = '/api/medication-schedule/'.$first['medicationScheduleId'];
        $this->request('DELETE', $path, 404, token: $this->second['token']);
        $this->request('DELETE', $path, 204, token: $this->token);
        $remaining = $this->request('GET', '/api/medication-schedule', 200, token: $this->token);
        $ids = array_column($remaining['member'], 'medicationScheduleId');
        self::assertSame(3, $remaining['totalItems']);
        self::assertNotContains($first['medicationScheduleId'], $ids);
        foreach ([$second, $noon, $evening] as $entry) {
            self::assertContains($entry['medicationScheduleId'], $ids);
        }
        $this->request('DELETE', $path, 404, token: $this->token);
    }

    public function testScheduleInputValidation(): void
    {
        $this->authenticateUsers();
        $id = $this->medicine('Validation medicine', 'Description');
        foreach (['lunch', 'dinner', 'invalid', ''] as $time) {
            $this->request('POST', '/api/medication-schedule', 422, ['timeOfDay' => $time, 'medicineId' => $id], $this->token);
        }
        $this->request('POST', '/api/medication-schedule', 422, ['timeOfDay' => 'morning', 'medicineId' => 0], $this->token);
        $this->request('POST', '/api/medication-schedule', 404, ['timeOfDay' => 'morning', 'medicineId' => 999999], $this->token);
        self::assertSame(0, $this->request('GET', '/api/medication-schedule', 200, token: $this->token)['totalItems']);
    }

    private function medicine(string $name, string $description): int
    {
        return (int) $this->connection->fetchOne('INSERT INTO medicine (name, dose, description) VALUES (?, ?, ?) RETURNING id', [$name, 1, $description]);
    }
}
