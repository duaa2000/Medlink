<?php

namespace App\Services\Discovery;

use App\Models\Doctor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Public doctor discovery.
 *
 * Read-only. Every filter value that reaches SQL is either bound as a parameter
 * or drawn from an allowlist — no user input is ever interpolated, including the
 * sort direction and the haversine coordinates.
 */
class DoctorDirectoryService
{
    /**
     * Sortable values the client may name. Anything else is rejected upstream by
     * the Form Request; this array is the second line of defence so a new caller
     * cannot smuggle a column name in.
     *
     * @var list<string>
     */
    private const SORTS = ['name', 'nearest'];

    private const EARTH_RADIUS_KM = 6371;

    /**
     * @param  array<string, mixed>  $criteria
     */
    public function searchDoctors(array $criteria): LengthAwarePaginator
    {
        $latitude = $criteria['latitude'] ?? null;
        $longitude = $criteria['longitude'] ?? null;
        $hasCoordinates = $latitude !== null && $longitude !== null;

        $query = Doctor::query()
            ->where('doctors.status', 'active')
            ->with([
                'specialization',
                // scheduleTemplates is loaded here so the list can carry each
                // clinic's working hours: the mobile app has no doctor-detail
                // screen, so the patient picks a clinic straight from these
                // results. Eager-loading keeps the page at a fixed query count
                // no matter how many doctors or clinics it holds.
                //
                // Clinics are ordered explicitly: without it the database may
                // return them in any order, which makes the card unstable
                // between identical requests.
                'clinics' => fn ($q) => $q->where('status', 'active')
                    ->orderBy('id')
                    ->with(['governorate', 'scheduleTemplates']),
            ])
            // A doctor with no operating clinic is not discoverable: there is
            // nowhere to book. This also removes doctors whose every clinic has
            // an inactive subscription.
            ->whereHas('clinics', fn (Builder $q) => $q->where('status', 'active'));

        $this->applyNameSearch($query, $criteria['q'] ?? null);
        $this->applySpecialization($query, $criteria['specialization_id'] ?? null);
        $this->applyGovernorate($query, $criteria['governorate_id'] ?? null);

        if ($hasCoordinates) {
            $this->applyDistance($query, (float) $latitude, (float) $longitude);
        }

        $this->applySort($query, $criteria['sort'] ?? null, $hasCoordinates);

        return $query->paginate(
            // Ten rather than fifteen: each result now embeds full clinic detail
            // and working hours, so a page is far heavier than it was.
            perPage: (int) ($criteria['per_page'] ?? 10),
            page: (int) ($criteria['page'] ?? 1),
        );
    }

    private function applyNameSearch(Builder $query, ?string $term): void
    {
        if ($term === null || trim($term) === '') {
            return;
        }

        // Bound parameter; the wildcards are ours, and LIKE metacharacters in the
        // term are escaped so a '%' cannot widen the search.
        $escaped = addcslashes($term, '%_\\');

        $query->where('doctors.full_name', 'like', '%'.$escaped.'%');
    }

    private function applySpecialization(Builder $query, mixed $specializationId): void
    {
        if ($specializationId === null) {
            return;
        }

        $query->where('doctors.specialization_id', (int) $specializationId);
    }

    /**
     * Governorate lives on clinics, not doctors, so this matches a doctor who has
     * ANY active clinic in that governorate. A doctor practising in two
     * governorates matches a query for either.
     */
    private function applyGovernorate(Builder $query, mixed $governorateId): void
    {
        if ($governorateId === null) {
            return;
        }

        $query->whereHas(
            'clinics',
            fn (Builder $q) => $q->where('status', 'active')->where('governorate_id', (int) $governorateId)
        );
    }

    /**
     * Distance to the doctor's nearest active clinic, as a correlated subquery.
     *
     * Coordinates are passed as bindings, never interpolated into the SQL string.
     */
    private function applyDistance(Builder $query, float $latitude, float $longitude): void
    {
        $haversine = sprintf(
            '(SELECT MIN(%d * ACOS(LEAST(1.0, GREATEST(-1.0, '
            .'COS(RADIANS(?)) * COS(RADIANS(clinics.latitude)) '
            .'* COS(RADIANS(clinics.longitude) - RADIANS(?)) '
            .'+ SIN(RADIANS(?)) * SIN(RADIANS(clinics.latitude)))))) '
            .'FROM clinics WHERE clinics.doctor_id = doctors.id '
            .'AND clinics.status = ? AND clinics.deleted_at IS NULL '
            .'AND clinics.latitude IS NOT NULL AND clinics.longitude IS NOT NULL)',
            self::EARTH_RADIUS_KM
        );

        $query->select('doctors.*')
            ->selectRaw(
                $haversine.' as nearest_distance_km',
                [$latitude, $longitude, $latitude, 'active']
            );
    }

    private function applySort(Builder $query, ?string $sort, bool $hasCoordinates): void
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'name';

        if ($sort === 'nearest' && $hasCoordinates) {
            // Doctors with no geocoded clinic sort last rather than first.
            $query->orderByRaw('nearest_distance_km IS NULL')
                ->orderBy('nearest_distance_km');

            return;
        }

        $query->orderBy('doctors.full_name');
    }
}
