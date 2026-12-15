<?php

declare(strict_types=1);

namespace App\Tests\Functional;

final class WatchHeartTest extends ApiTestCase
{
    private const string INSTALLATION = 'd8f12268-34fc-4b5c-9446-38b7f285b7ce';
    private const int START = 1796580000000;

    private function record(string $id = 'heart-1', int $sequence = 1): array
    {
        return ['recordId' => $id, 'sequence' => $sequence, 'sourcePackage' => 'com.fitbit.FitbitMobile',
            'startMs' => self::START, 'endMs' => self::START + 60000, 'modifiedMs' => self::START + 60000,
            'device' => ['manufacturer' => 'Fitbit', 'model' => 'Charge 6', 'type' => 1],
            'samples' => [['timeMs' => self::START + 1000, 'bpm' => 60], ['timeMs' => self::START + 2000, 'bpm' => 120]]];
    }

    private function batch(array $records, string $installation = self::INSTALLATION): array
    {
        return ['installationId' => $installation, 'records' => $records];
    }

    private function summary(?string $token = null, string $extra = ''): array
    {
        return $this->request('GET', '/api/watch-heart/summary?fromMs='.self::START.'&toMs='.(self::START + 86400000).$extra, 200, token: $token ?? $this->token);
    }

    public function testImportIsIdempotentVersionedAtomicAndUserScoped(): void
    {
        $this->authenticateUsers();
        $record = $this->record();
        $first = $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$record]), $this->token);
        self::assertSame(1, $first['applied']);
        self::assertSame([['recordId' => 'heart-1', 'sequence' => 1]], $first['acknowledged']);
        self::assertSame(0, $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$record]), $this->token)['applied']);
        $summary = $this->summary();
        self::assertSame(2, $summary['totalSamples']);
        self::assertEquals(90, $summary['points'][0]['average']);
        self::assertSame(60, $summary['points'][0]['minimum']);
        self::assertSame(120, $summary['points'][0]['maximum']);
        self::assertSame(self::START + 2000, $summary['lastSampleMs']);
        self::assertStringContainsString('no-store', $this->responseHeaders['cache-control']);
        self::assertSame(0, $this->summary($this->second['token'])['totalSamples']);
        self::assertSame(0, $this->summary(extra: '&sourcePackage=another.app')['totalSamples']);

        $replacement = $this->record(sequence: 3);
        $replacement['samples'] = [['timeMs' => self::START + 1000, 'bpm' => 80]];
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$replacement]), $this->token);
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$record]), $this->token);
        self::assertSame(1, $this->summary()['totalSamples']);
        // Conflicting retry rolls back every operation in the batch, including earlier records.
        $conflict = $replacement;
        $conflict['samples'][0]['bpm'] = 81;
        $this->request('POST', '/api/watch-heart/import', 409, $this->batch([$this->record('aaa-new'), $conflict]), $this->token);
        self::assertSame(1, $this->summary()['totalSamples']);
        $deletion = ['recordId' => 'heart-1', 'sequence' => 4, 'sourcePackage' => 'com.fitbit.FitbitMobile', 'deleted' => true];
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$deletion]), $this->token);
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$replacement]), $this->token);
        self::assertSame([], $this->summary()['points']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_record'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM heart_parameters'));
    }

    public function testChartBucketsAreBoundedKeepGapsAndDeduplicateTwoPhones(): void
    {
        $this->authenticateUsers();
        $records = [];
        for ($i = 0; $i < 100; ++$i) {
            $record = $this->record('heart-'.$i, $i + 1);
            $record['startMs'] += $i * 60000;
            $record['endMs'] += $i * 60000;
            $record['samples'] = [['timeMs' => $record['startMs'], 'bpm' => 70 + $i % 20]];
            $records[] = $record;
        }
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch($records), $this->token);
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch($records, 'a8f12268-34fc-4b5c-9446-38b7f285b7ce'), $this->token);
        $summary = $this->summary(extra: '&maxPoints=16');
        self::assertSame(100, $summary['totalSamples']);
        self::assertLessThanOrEqual(16, \count($summary['points']));
        self::assertLessThan(16, \count($summary['points']), 'Empty buckets must not be fabricated as zeros.');
        self::assertSame(200, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
    }

    public function testValidationAuthenticationAndBatchLimits(): void
    {
        $this->authenticateUsers();
        $this->request('POST', '/api/watch-heart/import', 401, $this->batch([$this->record()]));
        $this->request('GET', '/api/watch-heart/summary?fromMs='.self::START.'&toMs='.(self::START + 60000), 401);
        foreach ([['samples' => []], ['samples' => [['timeMs' => self::START - 1, 'bpm' => 70]]],
            ['samples' => [['timeMs' => self::START, 'bpm' => 301]]], ['sequence' => '1'], ['deleted' => 'false'], ['endMs' => self::START - 1]] as $invalid) {
            $this->request('POST', '/api/watch-heart/import', 400, $this->batch([array_replace($this->record(), $invalid)]), $this->token);
        }
        $this->request('POST', '/api/watch-heart/import', 400, $this->batch(array_fill(0, 101, $this->record())), $this->token);
        $this->request('POST', '/api/watch-heart/import', 400, $this->batch([$this->record(), $this->record()]), $this->token);
        $large = $this->record();
        $large['samples'] = array_fill(0, 5000, ['timeMs' => self::START, 'bpm' => 80]);
        $this->request('POST', '/api/watch-heart/import', 400, $this->batch([$large, array_replace($large, ['recordId' => '2']), array_replace($large, ['recordId' => '3'])]), $this->token);
        $this->request('GET', '/api/watch-heart/summary?fromMs=invalid&toMs=1', 400, token: $this->token);
        $this->request('GET', '/api/watch-heart/summary?fromMs='.self::START.'&toMs='.(self::START + 367 * 86400000), 400, token: $this->token);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
    }

    public function testInstantRecordsInclusiveSampleEndpointsAndBodyLimit(): void
    {
        $this->authenticateUsers();
        $record = $this->record();
        $record['endMs'] = $record['startMs'];
        $record['samples'] = [['timeMs' => self::START, 'bpm' => 72]];
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$record]), $this->token);
        self::assertSame(1, $this->summary()['totalSamples']);
        $this->request('GET', '/api/watch-heart/summary?fromMs='.(self::START + 1).'&toMs='.(self::START + 60000), 200, token: $this->token);
        $this->request('POST', '/api/watch-heart/import', 413, $this->batch([$record]) + ['oversized' => str_repeat('x', 2097152)], $this->token);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
    }

    public function testJsonClientContractAndApiPlatformDocumentation(): void
    {
        $this->authenticateUsers();
        $result = $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$this->record()]), $this->token, 'application/json');
        self::assertSame(['installationId', 'acknowledged', 'applied'], array_keys($result));
        self::assertSame(self::INSTALLATION, $result['installationId']);
        self::assertStringContainsString('no-store', $this->responseHeaders['cache-control']);
        $summary = $this->request('GET', '/api/watch-heart/summary?fromMs='.self::START.'&toMs='.(self::START + 60000), 200, token: $this->token, format: 'application/json');
        self::assertSame(['fromMs', 'toMs', 'bucketMs', 'sourcePackage', 'totalSamples', 'lastSampleMs', 'points'], array_keys($summary));
        self::assertSame(2, $summary['totalSamples']);
        self::assertNull($summary['sourcePackage']);
        self::assertStringContainsString('no-store', $this->responseHeaders['cache-control']);

        $docs = $this->request('GET', '/api/docs.jsonopenapi', 200, token: $this->token, format: 'application/vnd.openapi+json');
        $import = $docs['paths']['/api/watch-heart/import']['post'];
        self::assertArrayHasKey('200', $import['responses']);
        self::assertArrayHasKey('application/json', $import['requestBody']['content']);
        self::assertArrayHasKey('get', $docs['paths']['/api/watch-heart/summary']);
    }

    public function testMalformedResourceFieldsAndQueryParametersAreRejected(): void
    {
        $this->authenticateUsers();
        foreach ([[], ['installationId' => 123, 'records' => []], ['installationId' => self::INSTALLATION, 'records' => 'invalid']] as $body) {
            $this->request('POST', '/api/watch-heart/import', 400, $body, $this->token);
        }
        foreach (['', '?fromMs[]=1&toMs=2', '?fromMs='.self::START.'&toMs='.(self::START + 1).'&maxPoints=15', '?fromMs='.self::START.'&toMs='.(self::START + 1).'&sourcePackage[]=invalid'] as $query) {
            $this->request('GET', '/api/watch-heart/summary'.$query, 400, token: $this->token);
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_record'));
    }

    public function testReplacementRollbackRetryAndTombstoneMetadata(): void
    {
        $this->authenticateUsers();
        $first = $this->record('a-first');
        $last = $this->record('z-last');
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$first, $last]), $this->token);

        $replacement = $this->record('a-first', 2);
        $replacement['device']['model'] = 'Replacement device';
        $replacement['samples'] = [['timeMs' => self::START + 1000, 'bpm' => 95]];
        $conflict = $last;
        $conflict['samples'][0]['bpm'] = 61;
        $this->request('POST', '/api/watch-heart/import', 409, $this->batch([$replacement, $conflict]), $this->token);
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT sequence FROM watch_heart_record WHERE external_id = 'a-first'"));
        self::assertSame('Charge 6', $this->connection->fetchOne("SELECT device->>'model' FROM watch_heart_record WHERE external_id = 'a-first'"));

        $result = $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$replacement]), $this->token);
        self::assertSame(1, $result['applied']);
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT sequence FROM watch_heart_record WHERE external_id = 'a-first'"));
        self::assertSame('Replacement device', $this->connection->fetchOne("SELECT device->>'model' FROM watch_heart_record WHERE external_id = 'a-first'"));

        $deleted = ['recordId' => 'a-first', 'sequence' => 3, 'sourcePackage' => $first['sourcePackage'], 'deleted' => true];
        $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$deleted]), $this->token);
        $metadata = $this->connection->fetchAssociative("SELECT start_ms, end_ms, modified_ms, device FROM watch_heart_record WHERE external_id = 'a-first'");
        self::assertSame(['start_ms' => null, 'end_ms' => null, 'modified_ms' => null, 'device' => null], $metadata);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
        self::assertSame(0, $this->request('POST', '/api/watch-heart/import', 200, $this->batch([$replacement]), $this->token)['applied']);
    }

    public function testMaximumSampleBatchCanBeImportedAndReplayed(): void
    {
        $this->authenticateUsers();
        $record = $this->record();
        $record['samples'] = [];
        for ($i = 0; $i < 5000; ++$i) {
            $record['samples'][] = ['timeMs' => self::START + $i, 'bpm' => 72];
        }
        $batch = $this->batch([$record, array_replace($record, ['recordId' => 'heart-2'])]);
        self::assertSame(2, $this->request('POST', '/api/watch-heart/import', 200, $batch, $this->token)['applied']);
        self::assertSame(10000, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
        self::assertSame(5000, $this->summary()['totalSamples']);
        self::assertSame(0, $this->request('POST', '/api/watch-heart/import', 200, $batch, $this->token)['applied']);
        self::assertSame(10000, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM watch_heart_sample'));
    }
}
