<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private const ACTION = 'office.geofence_default_corrected';

    private const LATITUDE = 28.614679;

    private const LONGITUDE = 77.366101;

    public function up(): void
    {
        $correctedOffices = DB::transaction(function (): int {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            $corrected = 0;
            $offices = DB::table('offices')
                ->whereIn('code', ['EEV-HQ', 'EEV-NOIDA-001'])
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->get(['id', 'code', 'address_line_1', 'city', 'latitude', 'longitude', 'geofence_radius_meters']);

            foreach ($offices as $office) {
                $address = mb_strtolower((string) $office->address_line_1);
                if (mb_strtolower((string) $office->city) !== 'noida' || ! str_contains($address, 'c56a/25')) {
                    continue;
                }

                $radius = $office->geofence_radius_meters === null
                    ? ($office->code === 'EEV-HQ' ? 250 : 100)
                    : (int) $office->geofence_radius_meters;
                if ($this->isAtPublishedPin($office->latitude, $office->longitude)
                    && $office->geofence_radius_meters !== null) {
                    continue;
                }

                $before = [
                    'latitude' => $office->latitude === null ? null : (float) $office->latitude,
                    'longitude' => $office->longitude === null ? null : (float) $office->longitude,
                    'geofence_radius_meters' => $office->geofence_radius_meters === null ? null : (int) $office->geofence_radius_meters,
                ];
                $after = [
                    'latitude' => self::LATITUDE,
                    'longitude' => self::LONGITUDE,
                    'geofence_radius_meters' => $radius,
                ];

                DB::table('offices')->where('id', $office->id)->update($after + ['updated_at' => $now]);
                DB::table('audit_logs')->insert([
                    'actor_user_id' => null,
                    'action' => self::ACTION,
                    'entity_type' => 'office',
                    'entity_id' => $office->id,
                    'reason' => 'Aligned the configured Noida office pin with the published C56A/25 Sector 62 location; preserved its radius.',
                    'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
                    'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
                    'occurred_at_utc' => $now,
                ]);
                $corrected++;
            }

            return $corrected;
        });

        Log::notice('office.geofence_default_correction_applied', ['corrected_offices' => $correctedOffices]);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            $reverted = [];
            $events = DB::table('audit_logs')->where('action', self::ACTION)->orderByDesc('id')->get();

            foreach ($events as $event) {
                $officeId = (int) $event->entity_id;
                if (isset($reverted[$officeId])) {
                    continue;
                }

                $office = DB::table('offices')->where('id', $officeId)->first(['latitude', 'longitude', 'geofence_radius_meters']);
                $before = json_decode((string) $event->before_state, true);
                $after = json_decode((string) $event->after_state, true);
                if ($office === null || ! is_array($before) || ! is_array($after)
                    || ! $this->stateMatches($office, $after)) {
                    continue;
                }

                DB::table('offices')->where('id', $officeId)->update($before + ['updated_at' => $now]);
                DB::table('audit_logs')->insert([
                    'actor_user_id' => null,
                    'action' => 'office.geofence_default_correction_rolled_back',
                    'entity_type' => 'office',
                    'entity_id' => $officeId,
                    'reason' => 'Reverted the default Noida office pin migration because the stored geofence still matched its migration value.',
                    'before_state' => json_encode($after, JSON_THROW_ON_ERROR),
                    'after_state' => json_encode($before, JSON_THROW_ON_ERROR),
                    'occurred_at_utc' => $now,
                ]);
                $reverted[$officeId] = true;
            }
        });
    }

    private function isAtPublishedPin(mixed $latitude, mixed $longitude): bool
    {
        return is_numeric($latitude) && is_numeric($longitude)
            && abs((float) $latitude - self::LATITUDE) < 0.00001
            && abs((float) $longitude - self::LONGITUDE) < 0.00001;
    }

    /** @param array{latitude: mixed, longitude: mixed, geofence_radius_meters: mixed} $state */
    private function stateMatches(object $office, array $state): bool
    {
        foreach (['latitude', 'longitude'] as $coordinate) {
            if ($state[$coordinate] === null) {
                if ($office->{$coordinate} !== null) {
                    return false;
                }
            } elseif (! is_numeric($office->{$coordinate}) || abs((float) $office->{$coordinate} - (float) $state[$coordinate]) > 0.0000001) {
                return false;
            }
        }

        return ($office->geofence_radius_meters === null && $state['geofence_radius_meters'] === null)
            || (is_numeric($office->geofence_radius_meters) && is_numeric($state['geofence_radius_meters'])
                && (int) $office->geofence_radius_meters === (int) $state['geofence_radius_meters']);
    }
};
