<?php

namespace App\Faculty;

use App\Models\FacultyDirectory;
use App\Models\FacultyDirectorySource;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DirectoryIntake
{
    public function receive(string $key, string $label, array $payload, ?string $reason = null): FacultyDirectorySource
    {
        return DB::transaction(function () use ($key, $label, $payload, $reason) {
            $this->lock();
            $existing = FacultyDirectorySource::where('source_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }
            $matches = $this->matches($payload['person']['name'] ?? '', $payload['person']['personal_email'] ?? null);
            if ($reason !== null || $matches->isNotEmpty() || empty($payload['person']['name'])) {
                return FacultyDirectorySource::create([
                    'source_key' => $key, 'source_label' => $label, 'state' => 'pending',
                    'reason' => $reason ?? ($matches->isNotEmpty() ? 'Possible existing faculty record.' : 'The name is missing.'),
                    'payload' => $payload,
                ]);
            }
            $person = $this->create($payload);

            return FacultyDirectorySource::create([
                'source_key' => $key, 'source_label' => $label, 'state' => 'completed',
                'directory_id' => $person->id, 'resolved_at' => now(),
            ]);
        });
    }

    public function matches(string $name, ?string $email = null)
    {
        $normalized = $this->normalizedName($name);
        if ($normalized === '' && ! $email) {
            return collect();
        }

        return FacultyDirectory::withTrashed()->get()->filter(function (FacultyDirectory $person) use ($normalized, $email) {
            if ($email && (strcasecmp(trim($email), trim((string) $person->personal_email)) === 0 || strcasecmp(trim($email), trim((string) $person->cgms_email)) === 0)) {
                return true;
            }
            $other = $this->normalizedName($person->name);
            if ($normalized === '' || $other === '') {
                return false;
            }
            if ($normalized === $other) {
                return true;
            }
            similar_text($normalized, $other, $similarity);

            return $similarity >= 90;
        })->values();
    }

    public function resolve(FacultyDirectorySource $source, User $user, ?int $directoryId, ?string $name = null, ?string $status = null): FacultyDirectory
    {
        return DB::transaction(function () use ($source, $user, $directoryId, $name, $status) {
            $this->lock();
            $source = FacultyDirectorySource::whereKey($source->id)->lockForUpdate()->firstOrFail();
            if ($source->state !== 'pending' || $source->payload === null) {
                throw ValidationException::withMessages(['review' => 'This item has already been resolved.']);
            }
            if ($source->directory_id !== null) {
                throw ValidationException::withMessages(['review' => 'This source has already been added. Review its remaining issue instead.']);
            }

            $payload = $source->payload;
            if ($name !== null && trim($name) !== '') {
                $payload['person']['name'] = trim($name);
            }
            if ($status !== null) {
                $payload['person']['status'] = $status;
            }
            if ($directoryId === null && empty($payload['person']['name'])) {
                throw ValidationException::withMessages(['name' => 'Enter a name before creating a directory entry.']);
            }
            if ($directoryId === null) {
                $person = $this->create($payload);
            } else {
                $person = FacultyDirectory::whereKey($directoryId)->lockForUpdate()->firstOrFail();
                $this->merge($person, $payload);
            }
            $source->update(['state' => 'completed', 'directory_id' => $person->id,
                'resolved_by' => $user->id, 'resolved_at' => now()]);

            return $person;
        });
    }

    public function mergeExactPending(): array
    {
        return DB::transaction(function () {
            $this->lock();
            $totals = ['merged' => 0, 'needs_review' => 0, 'ambiguous' => 0];
            $sources = FacultyDirectorySource::where('state', 'pending')->whereNull('directory_id')->lockForUpdate()->get();
            foreach ($sources as $source) {
                $incoming = $source->payload['person'] ?? [];
                $name = $this->exactName($incoming['name'] ?? '');
                $emails = $this->exactEmails($incoming);
                $matches = FacultyDirectory::withTrashed()->get()->filter(function (FacultyDirectory $person) use ($name, $emails) {
                    return ($name !== '' && $name === $this->exactName($person->name))
                        || count(array_intersect($emails, $this->exactEmails($person->only(['personal_email', 'cgms_email'])))) > 0;
                });
                if ($matches->count() !== 1 || $matches->first()->trashed()) {
                    if ($matches->isNotEmpty()) {
                        $totals['ambiguous']++;
                    }

                    continue;
                }
                $person = FacultyDirectory::whereKey($matches->first()->id)->lockForUpdate()->firstOrFail();
                $this->merge($person, $source->payload);
                $attributes = ['directory_id' => $person->id];
                if ($source->reason === 'Possible existing faculty record.') {
                    $attributes += ['state' => 'completed', 'resolved_at' => now()];
                } else {
                    $totals['needs_review']++;
                }
                $source->update($attributes);
                $totals['merged']++;
            }

            return $totals;
        });
    }

    public function markReviewed(FacultyDirectorySource $source, User $user): FacultyDirectory
    {
        return DB::transaction(function () use ($source, $user) {
            $this->lock();
            $source = FacultyDirectorySource::whereKey($source->id)->lockForUpdate()->firstOrFail();
            if ($source->state !== 'pending' || $source->directory_id === null) {
                throw ValidationException::withMessages(['review' => 'This item is not awaiting review after being added.']);
            }
            $person = FacultyDirectory::whereKey($source->directory_id)->lockForUpdate()->first();
            if ($person === null) {
                throw ValidationException::withMessages(['review' => 'Restore the directory entry before completing this review.']);
            }
            $source->update(['state' => 'completed', 'resolved_by' => $user->id, 'resolved_at' => now()]);

            return $person;
        });
    }

    public function addUnmatchedPending(): array
    {
        return DB::transaction(function () {
            $this->lock();
            $totals = ['added' => 0, 'needs_review' => 0, 'possible_matches' => 0, 'missing_name' => 0];
            $sources = FacultyDirectorySource::where('state', 'pending')->whereNull('directory_id')
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($sources as $source) {
                $incoming = $source->payload['person'] ?? [];
                $name = trim($incoming['name'] ?? '');
                if ($name === '' || mb_strlen($name) > 255 || $this->normalizedName($name) === '') {
                    $totals['missing_name']++;

                    continue;
                }
                $matches = $this->matches($name);
                foreach ($this->exactEmails($incoming) as $email) {
                    $matches = $matches->merge($this->matches('', $email));
                }
                if ($matches->isNotEmpty()) {
                    $totals['possible_matches']++;

                    continue;
                }
                $person = $this->create($source->payload);
                $attributes = ['directory_id' => $person->id];
                if ($source->reason === 'Possible existing faculty record.') {
                    $attributes += ['state' => 'completed', 'resolved_at' => now()];
                } else {
                    $totals['needs_review']++;
                }
                $source->update($attributes);
                $totals['added']++;
            }

            return $totals;
        });
    }

    public function mergeTrailingSeparatorMatches(): array
    {
        return DB::transaction(function () {
            $this->lock();
            $totals = ['merged' => 0, 'needs_review' => 0, 'uncertain' => 0, 'cleaned_names' => 0];
            foreach (FacultyDirectory::lockForUpdate()->get() as $person) {
                $cleaned = self::withoutTrailingSeparator($person->name);
                if ($cleaned !== '' && $cleaned !== $person->name) {
                    $person->name = $cleaned;
                    $person->version++;
                    $person->save();
                    $totals['cleaned_names']++;
                }
            }
            $sources = FacultyDirectorySource::where('state', 'pending')->whereNull('directory_id')
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($sources as $source) {
                $incoming = $source->payload['person'] ?? [];
                $name = $incoming['name'] ?? '';
                $cleaned = self::withoutTrailingSeparator($name);
                if ($cleaned === '' || $cleaned === $name) {
                    continue;
                }
                $matches = $this->matches($cleaned);
                foreach ($this->exactEmails($incoming) as $email) {
                    $matches = $matches->merge($this->matches('', $email));
                }
                $matches = $matches->unique('id')->values();
                if ($matches->count() !== 1 || $matches->first()->trashed()
                    || $this->exactName($cleaned) !== $this->exactName(self::withoutTrailingSeparator($matches->first()->name))) {
                    $totals['uncertain']++;

                    continue;
                }
                $person = FacultyDirectory::whereKey($matches->first()->id)->lockForUpdate()->firstOrFail();
                $this->merge($person, $source->payload);
                $attributes = ['directory_id' => $person->id];
                if ($source->reason === 'Possible existing faculty record.') {
                    $attributes += ['state' => 'completed', 'resolved_at' => now()];
                } else {
                    $totals['needs_review']++;
                }
                $source->update($attributes);
                $totals['merged']++;
            }

            return $totals;
        });
    }

    public static function withoutTrailingSeparator(string $name): string
    {
        return preg_replace('/\s+[-–—]+\s*$/u', '', $name);
    }

    public function lock(): void
    {
        DB::table('faculty_directory_intake_lock')->where('id', 1)->lockForUpdate()->firstOrFail();
    }

    private function create(array $payload): FacultyDirectory
    {
        $person = FacultyDirectory::create($payload['person']);
        foreach ($payload['details'] ?? [] as $detail) {
            $person->details()->create($detail);
        }

        return $person;
    }

    private function merge(FacultyDirectory $person, array $payload): void
    {
        $updates = [];
        foreach ($payload['person'] as $field => $value) {
            if (str_starts_with($field, 'program_') || str_starts_with($field, 'role_')) {
                if ($value) {
                    $updates[$field] = true;
                }
            } elseif ($field !== 'name' && $value !== null && $value !== '' && $person->{$field} === null) {
                $updates[$field] = $value;
            }
        }
        $person->fill($updates);
        $person->version++;
        $person->save();
        foreach ($payload['details'] ?? [] as $detail) {
            $person->details()->firstOrCreate($detail);
        }
    }

    private function normalizedName(string $name): string
    {
        $name = Str::lower(Str::ascii($name));
        $parts = preg_split('/[^a-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        sort($parts);

        return implode(' ', $parts);
    }

    private function exactName(string $name): string
    {
        $name = trim($name);
        $parts = explode(',', $name);
        if (count($parts) === 2) {
            $name = trim($parts[1]).' '.trim($parts[0]);
        }

        return mb_strtolower(preg_replace('/\s+/u', ' ', $name));
    }

    private function exactEmails(array $person): array
    {
        return array_values(array_filter(array_map(
            fn ($email) => mb_strtolower(trim((string) $email)),
            [$person['personal_email'] ?? '', $person['cgms_email'] ?? ''],
        ), fn ($email) => $email !== ''));
    }
}
