<?php

namespace App\Http\Controllers;

use App\Models\AssociationKey;
use App\Models\User;
use App\Notifications\KeyDelegated;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AssociationKeyController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $keys = AssociationKey::with(['owner', 'holder', 'logs.actor'])->orderBy('name')->get();

        $canManage = Gate::allows('manage-keys');
        $canDelegateAny = $canManage || $keys->contains('owner_id', $user->id);

        return view('keys.index', [
            'keys' => $keys,
            'canManage' => $canManage,
            // Proprietari possibili: solo il CD (ADMIN e CD)
            'owners' => $canManage ? User::role(['ADMIN', 'CD'])->orderBy('name')->get(['id', 'name']) : collect(),
            // A chi si può prestare una chiave: chiunque sia registrato
            'people' => $canDelegateAny ? User::orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-keys');

        $data = $this->validatedKey($request);
        $key = AssociationKey::create($data);
        $key->addLog('created', $request->user(), null, $key->owner->name, null);

        return redirect()->route('keys.index')->with('success', "Chiave «{$key->name}» creata.");
    }

    public function update(Request $request, AssociationKey $key): RedirectResponse
    {
        Gate::authorize('manage-keys');

        $data = $this->validatedKey($request, $key);
        $oldOwner = $key->owner;
        $oldName = $key->name;
        $oldNotes = $key->notes;

        DB::transaction(function () use ($key, $data, $request, $oldOwner, $oldName, $oldNotes) {
            $key->fill($data);

            // Se il nuovo proprietario è anche chi ha la chiave in prestito, la chiave torna a lui e basta.
            if ($key->isDelegated() && $key->holder_id === (int) $data['owner_id']) {
                $key->forceFill([
                    'holder_id' => null, 'holder_name' => null, 'delegation_reason' => null,
                    'delegated_at' => null, 'expected_return_on' => null,
                ]);
            }

            $key->save();

            if ($key->owner_id !== $oldOwner->id) {
                $key->addLog('owner_changed', $request->user(), $oldOwner->name, $key->fresh('owner')->owner->name);
            }

            if ($key->name !== $oldName || $key->notes !== $oldNotes) {
                $key->addLog('updated', $request->user(), $oldName, $key->name);
            }
        });

        return redirect()->route('keys.index')->with('success', "Chiave «{$key->name}» aggiornata.");
    }

    public function destroy(AssociationKey $key): RedirectResponse
    {
        Gate::authorize('manage-keys');

        $name = $key->name;
        $key->delete();

        return redirect()->route('keys.index')->with('success', "Chiave «{$name}» eliminata.");
    }

    public function delegate(Request $request, AssociationKey $key): RedirectResponse
    {
        Gate::authorize('delegate-key', $key);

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
            return back()->withErrors(['holder_id' => 'Indica a chi presti la chiave.']);
        }

        if ($holderId && (int) $holderId === $key->owner_id) {
            return back()->withErrors(['holder_id' => 'Il proprietario ha già la chiave: scegli un\'altra persona.']);
        }

        $holder = $holderId ? User::findOrFail($holderId) : null;
        $returnOn = ! empty($data['expected_return_on']) ? Carbon::parse($data['expected_return_on']) : null;

        $key->delegateTo($holder, $holder ? null : $holderName, $data['reason'], $returnOn, $request->user());

        if ($holder) {
            $holder->notify(new KeyDelegated($key->fresh('owner')));
        }

        return redirect()->route('keys.index')->with('success', "Chiave «{$key->name}» affidata a {$key->holderLabel()}.");
    }

    public function return(Request $request, AssociationKey $key): RedirectResponse
    {
        Gate::authorize('return-key', $key);

        if (! $key->isDelegated()) {
            return back()->withErrors(['key' => 'La chiave è già con il proprietario.']);
        }

        $key->markReturned($request->user());

        return redirect()->route('keys.index')->with('success', "Chiave «{$key->name}» restituita a {$key->ownerLabel()}.");
    }

    private function validatedKey(Request $request, ?AssociationKey $key = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('association_keys', 'name')->ignore($key?->id)],
            'notes' => ['nullable', 'string', 'max:500'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
        ], [], ['name' => 'nome', 'owner_id' => 'proprietario']);

        $owner = User::findOrFail($data['owner_id']);
        if (! $owner->isStaff()) {
            abort(back()->withErrors(['owner_id' => 'Il proprietario deve far parte del CD (ruolo CD o Admin).'])->withInput());
        }

        $data['owner_id'] = (int) $data['owner_id'];

        return $data;
    }
}
