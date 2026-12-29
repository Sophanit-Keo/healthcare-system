<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\User;
use App\Services\StaffScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ChatController extends Controller
{
    public function __construct(private readonly StaffScopeService $staffScopeService)
    {
    }

    public function index(): View
    {
        $userId = Auth::id();

        $messages = Message::query()
            ->where('sender_id', $userId)
            ->orWhere('receiver_id', $userId)
            ->orderByDesc('created_at')
            ->get();

        $patients = $this->contactsOf(Auth::user())
            ->orderBy('name')
            ->get();

        return view('Doctor.chat', [
            'messages' => $messages,
            'patients' => $patients,
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        $request->validate([
            'receiver_id' => ['required', 'exists:users,id'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
        ]);

        abort_unless($this->contactsOf($request->user())->whereKey($request->receiver_id)->exists(), 403);

        Message::create([
            'sender_id' => Auth::id(),
            'receiver_id' => (int) $request->receiver_id,
            'subject' => $request->subject,
            'body' => $request->body,
            'is_read' => false,
        ]);

        return redirect()
            ->route('doctor.chat')
            ->with('success', 'Message sent successfully!');
    }

    /**
     * Patients the doctor may read, and anyone who has already written to the doctor.
     */
    private function contactsOf(User $doctor): Builder
    {
        return User::query()->where(function (Builder $query) use ($doctor) {
            $this->staffScopeService->limitToReadablePatientAccounts($query, $doctor)
                ->orWhereIn('id', Message::query()->where('receiver_id', $doctor->id)->select('sender_id'));
        });
    }
}
