<?php
namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\User;
use App\Services\Subscribers\SubscriberDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriberController extends Controller
{
    public function __construct(private SubscriberDirectory $directory)
    {
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'plan' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in(SubscriberDirectory::STATUSES)],
            'sort' => ['nullable', Rule::in(SubscriberDirectory::SORTS)],
        ]);

        return view('team.subscribers', [
            'subscribers' => $this->directory->search($filters),
            'summary' => $this->directory->summary(),
            'plans' => Bundle::query()->orderByDesc('is_free')->orderBy('sort_order')->orderBy('id')->get(),
            'filters' => $filters,
        ]);
    }

    public function show(User $subscriber)
    {
        // Only seller accounts are subscribers: never team members or workspace sub-accounts.
        abort_unless($this->directory->sellers()->whereKey($subscriber->id)->exists(), 404);

        return view('team.subscriber-show', $this->directory->detail($subscriber));
    }
}
