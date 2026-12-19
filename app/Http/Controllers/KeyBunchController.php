<?php

namespace App\Http\Controllers;

use App\Models\KeyBunch;
use App\Models\User;
use App\Notifications\KeyBunchDelegated;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class KeyBunchController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $bunches = KeyBunch::with(['owner', 'holder', 'logs.actor'])->orderBy('name')->get();

        $canManage = Gate::allows('manage-key-bunches');
        $canDelegateAny = $canManage || $bunches->contains('owner_id', $user->id);

        return view('key-bunches.index', [
            'bunches' => $bunches,
            'canManage' => $canManage,
            // Proprietari possibili: solo il CD (ADMIN e CD)
            'owners' => $canManage ? User::role(['ADMIN', 'CD'])->orderBy('name')->get(['id', 'name']) : collect(),
            // A chi si può prestare un mazzo: chiunque sia registrato
            'people' => $canDelegateAny ? User::orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    /**
     * Aggiunge uno o più mazzi (tutti uguali): i nomi sono automatici, «Mazzo N» con N progressivo.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-key-bunches');

        $data = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:20'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['count' => 'numero di mazzi', 'owner_id' => 'proprietario']);

        $owner = $this->staffOwner((int) $data['owner_id']);
        $count = (int) ($data['count'] ?? 1);

        $names = DB::transaction(function () use ($count, $owner, $data, $request) {
            $next = KeyBunch::nextNumber();
            $names = [];

            for ($i = 0; $i < $count; $i++) {
                $bunch = KeyBunch::create([
                    'name' => 'Mazzo '.($next + $i),
                    'notes' => $data['notes'] ?? null,
                    'owner_id' => $owner->id,
                ]);
                $bunch->addLog('created', $request->user(), null, $owner->name);
                $names[] = $bunch->name;
            }

            return $names;
        });

        return redirect()->route('key-bunches.index')->with('success', count($names) === 1
            ? "{$names[0]} creato."
            : count($names).' mazzi creati ('.implode(', ', $names).').');
    }

    public function update(Request $request, KeyBunch $bunch): RedirectResponse
    {
        Gate::authorize('manage-key-bunches');

        $data = $this->validatedBunch($request, $bunch);
        $oldOwner = $bunch->owner;
        $oldName = $bunch->name;
        $oldNotes = $bunch->notes;

        DB::transaction(function () use ($bunch, $data, $request, $oldOwner, $oldName, $oldNotes) {
            $bunch->fill($data);

            // Se il nuovo proprietario è anche chi ha il mazzo in prestito, il mazzo torna a lui e basta.
            if ($bunch->isDelegated() && $bunch->holder_id === (int) $data['owner_id']) {
                $bunch->forceFill([
                    'holder_id' => null, 'holder_name' => null, 'delegation_reason' => null,
                    'delegated_at' => null, 'expected_return_on' => null,
                ]);
            }

            $bunch->save();

            if ($bunch->owner_id !== $oldOwner->id) {
                $bunch->addLog('owner_changed', $request->user(), $oldOwner->name, $bunch->fresh('owner')->owner->name);
            }

            if ($bunch->name !== $oldName || $bunch->notes !== $oldNotes) {
                $bunch->addLog('updated', $request->user(), $oldName, $bunch->name);
            }
        });

        return redirect()->route('key-bunches.index')->with('success', "{$bunch->name} aggiornato.");
    }

    public function destroy(KeyBunch $bunch): RedirectResponse
    {
        Gate::authorize('manage-key-bunches');

        $name = $bunch->name;
        $bunch->delete();

        return redirect()->route('key-bunches.index')->with('success', "{$name} eliminato.");
    }

    public function delegate(Request $request, KeyBunch $bunch): RedirectResponse
    {
        Gate::authorize('delegate-key-bunch', $bunch);

        $data = $request->validate([
            'holder_id' => ['nullable', 'integer', 'exists:users,id'],
            'holder_name' => ['nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'max:255'],
            'expected_return_on' => ['nullable', 'date', 'after_or_equal:today'],
        ], [], ['holder_id' => 'utente', 'holder_name' => 'nome', 'reason' => 'motivo']);

        $holderId = $data['holder_id'] ?? null;
        $holderName = trim((string) ($data['holder_name'] ?? ''));

        if ($holderId && $holderName !== '') {
            return back()->withErrors(['holder_id' => 'Scegli un utente registrato oppure scrivi il nome di una persona esterna, non entrambi.']);
        }

        if (! $holderId && $holderName === '') {
            return back()->withErrors(['holder_id' => 'Indica a chi presti il mazzo.']);
        }

        if ($holderId && (int) $holderId === $bunch->owner_id) {
            return back()->withErrors(['holder_id' => 'Il proprietario ha già il mazzo: scegli un\'altra persona.']);
        }

        $holder = $holderId ? User::findOrFail($holderId) : null;
        $returnOn = ! empty($data['expected_return_on']) ? Carbon::parse($data['expected_return_on']) : null;

        $bunch->delegateTo($holder, $holder ? null : $holderName, $data['reason'], $returnOn, $request->user());

        if ($holder) {
            $holder->notify(new KeyBunchDelegated($bunch->fresh('owner')));
        }

        return redirect()->route('key-bunches.index')->with('success', "{$bunch->name} affidato a {$bunch->holderLabel()}.");
    }

    public function return(Request $request, KeyBunch $bunch): RedirectResponse
    {
        Gate::authorize('return-key-bunch', $bunch);

        if (! $bunch->isDelegated()) {
            return back()->withErrors(['bunch' => 'Il mazzo è già con il proprietario.']);
        }

        $bunch->markReturned($request->user());

        return redirect()->route('key-bunches.index')->with('success', "{$bunch->name} restituito a {$bunch->ownerLabel()}.");
    }

    private function validatedBunch(Request $request, KeyBunch $bunch): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('key_bunches', 'name')->ignore($bunch->id)],
            'notes' => ['nullable', 'string', 'max:500'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
        ], [], ['name' => 'nome', 'owner_id' => 'proprietario']);

        $data['owner_id'] = $this->staffOwner((int) $data['owner_id'])->id;

        return $data;
    }

    /** Il proprietario di un mazzo deve far parte del CD (ruolo CD o Admin). */
    private function staffOwner(int $userId): User
    {
        $owner = User::findOrFail($userId);

        if (! $owner->isStaff()) {
            abort(back()->withErrors(['owner_id' => 'Il proprietario deve far parte del CD (ruolo CD o Admin).'])->withInput());
        }

        return $owner;
    }
}
