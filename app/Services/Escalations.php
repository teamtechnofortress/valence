<?php

namespace App\Services;

use App\Models\Escalation;
use App\Models\EscalationEvent;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Reports & Escalations. A report, once sent, is never edited or deleted: everything that happens to it
 * (seen, comment, status, assigned) is added to its history with the person and the time. That history
 * is the record of who was told what, and when. The website and the phone both come through here.
 */
class Escalations
{
    public const MOST_FILES = 5;

    /** @return array<string, array> the rules for a new report, shared by the website and the phone */
    public static function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:64'],
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(array_keys(Escalation::CATEGORIES))],
            'priority' => ['required', Rule::in(array_keys(Escalation::PRIORITIES))],
            'incident_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'location' => ['required', Rule::in(Escalation::LOCATIONS)],
            'description' => ['required', 'string', 'max:5000'],
            'owner_only' => ['nullable', 'boolean'],
            'files' => ['nullable', 'array', 'max:'.self::MOST_FILES],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'files.*.mimes' => 'An attachment must be a photo (JPG, PNG, WebP) or a PDF.',
            'files.*.max' => 'Each attachment must be smaller than 10 MB.',
            'files.max' => 'You can attach at most '.self::MOST_FILES.' files.',
            'incident_date.before_or_equal' => 'The date of the incident cannot be in the future.',
        ];
    }

    /** Owner, or someone allowed to review reports. */
    public function reviewer(User $user): bool
    {
        return $user->isOwner() || $user->hasPermission('escalations.manage');
    }

    /** @param  array<string, mixed>  $data  @param  array<int, UploadedFile>  $uploads */
    public function send(User $user, array $data, array $uploads = []): Escalation
    {
        $existing = Escalation::where('client_token', $data['token'])->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($user, $data, $uploads) {
            $report = Escalation::create([
                'client_token' => $data['token'], 'user_id' => $user->id, 'title' => $data['title'], 'category' => $data['category'],
                'priority' => $data['priority'], 'incident_date' => $data['incident_date'], 'location' => $data['location'],
                'description' => $data['description'], 'owner_only' => (bool) ($data['owner_only'] ?? false), 'status' => 'new',
            ]);
            $report->update(['number' => 'ESC-'.str_pad((string) Escalation::count(), 4, '0', STR_PAD_LEFT), 'files' => $this->store($report, $uploads) ?: null]);
            $this->note($report, $user, 'submitted', null, 'Report sent');
            ActivityLogger::log('create', 'Reports & Escalations', "Sent report {$report->number}: {$report->title}", $user);

            return $report;
        });
    }

    /**
     * Photos the phone sends after the report itself. Only the person who sent it may add them,
     * and only while there is room.
     *
     * @param  array<int, UploadedFile>  $uploads
     */
    public function attach(User $user, Escalation $report, array $uploads): void
    {
        abort_unless($report->user_id === $user->id, 403, 'Only the person who sent the report can add files to it.');
        $kept = $report->files ?? [];
        abort_if(count($kept) + count($uploads) > self::MOST_FILES, 422, 'You can attach at most '.self::MOST_FILES.' files.');
        $report->update(['files' => array_merge($kept, $this->store($report, $uploads))]);
        $this->note($report, $user, 'comment', null, count($uploads).' file(s) added');
    }

    /** The first time each other person opens a report is written down: it shows who was told, and when. */
    public function seen(User $user, Escalation $report): void
    {
        if ($report->user_id !== $user->id && ! $report->events()->where('type', 'seen')->where('user_id', $user->id)->exists()) {
            $this->note($report, $user, 'seen', null, 'Opened and read the report');
        }
    }

    public function comment(User $user, Escalation $report, string $body): void
    {
        $this->note($report, $user, 'comment', $body);
    }

    public function changeStatus(User $user, Escalation $report, string $status, ?string $body): void
    {
        abort_unless($this->reviewer($user), 403, 'Only the Manager or the Owner can change the status.');
        if ($status === $report->status && blank($body)) {
            return;
        }
        DB::transaction(function () use ($user, $report, $status, $body) {
            if ($status !== $report->status) {
                $this->note($report, $user, 'status', $body, Escalation::STATUSES[$report->status].' → '.Escalation::STATUSES[$status]);
                $report->update(['status' => $status, 'resolved_at' => $status === 'resolved' ? now() : null]);
                ActivityLogger::log('update', 'Reports & Escalations', "{$report->number} is now ".Escalation::STATUSES[$status], $user);
            } else {
                $this->note($report, $user, 'comment', $body);
            }
        });
    }

    public function assign(User $user, Escalation $report, User $person): void
    {
        abort_unless($this->reviewer($user), 403, 'Only the Manager or the Owner can assign a report.');
        $report->update(['assigned_to' => $person->id]);
        $this->note($report, $user, 'assigned', null, "Assigned to {$person->name}");
        ActivityLogger::log('update', 'Reports & Escalations', "{$report->number} assigned to {$person->name}", $user);
    }

    /** @return Collection<int, User> who a report can be handed to: reviewers, and only the Owner for an Owner-only report */
    public function assignable(Escalation $report)
    {
        return User::with('role')->get()->filter(fn (User $u) => $u->isActive() && ($report->owner_only ? $u->isOwner() : $this->reviewer($u)))->values();
    }

    public function folder(Escalation $report): string
    {
        return "escalations/{$report->business_id}/{$report->id}";
    }

    /** @param  array<int, UploadedFile>  $uploads  @return array<int, array{id: string, name: string}> */
    private function store(Escalation $report, array $uploads): array
    {
        $files = [];
        foreach ($uploads as $upload) {
            $id = Str::random(40).'.'.$upload->extension();
            $upload->storeAs($this->folder($report), $id, 'local');
            $files[] = ['id' => $id, 'name' => Str::limit($upload->getClientOriginalName(), 120, '')];
        }

        return $files;
    }

    private function note(Escalation $report, User $user, string $type, ?string $body = null, ?string $detail = null): void
    {
        EscalationEvent::create(['escalation_id' => $report->id, 'user_id' => $user->id, 'type' => $type, 'body' => $body, 'detail' => $detail]);
    }
}
