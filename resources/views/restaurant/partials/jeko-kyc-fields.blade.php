{{--
    Dossier exigé par Jèko pour créer le compte du commerce (KYC niveau 0).
    Catégories / activités et villes / communes : listes officielles Jèko ($activities, $locations,
    JekoGateway::onboardingActivities/Locations) ; saisie libre si Jèko ne les fournit pas.
    Variables : $kyc (valeurs déjà enregistrées), $activities, $locations, $revenueRanges, $countries.
--}}
@php
    $kyc = (array) ($kyc ?? []);
    $val = fn (string $key, $default = '') => old("kyc.$key", $kyc[$key] ?? $default);
    $currentRange = collect($revenueRanges)->search(fn ($r) => isset($kyc['estimated_revenue_low']) && (int) $kyc['estimated_revenue_low'] === $r[0] && (int) ($kyc['estimated_revenue_high'] ?? -1) === $r[1]);
    $input = 'w-full h-12 px-4 bg-white border border-neutral-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-primary-500';
@endphp

<div class="space-y-5"
     x-data="{
        activities: @js($activities),
        locations: @js($locations),
        category: @js($val('business_category')),
        activity: @js($val('business_category_activity')),
        city: @js($val('business_city')),
        municipality: @js($val('business_municipality')),
        get activityOptions() { return (this.activities.find(c => c.id === this.category) || {}).activities || []; },
        get municipalityOptions() { return (this.locations.find(c => c.id === this.city) || {}).municipalities || []; },
     }">

    <div class="rounded-xl bg-blue-50 border border-blue-200 p-4 text-sm text-blue-800">
        Jèko exige ces informations pour ouvrir le compte de paiement du commerce (vérification d'identité).
        Elles sont transmises uniquement à Jèko.
    </div>

    @if($errors->has('kyc.*'))
        <div class="rounded-xl bg-red-50 border border-red-200 p-4 text-sm text-red-700">
            Certaines informations sont manquantes ou invalides : vérifiez les champs signalés en rouge.
        </div>
    @endif

    {{-- Propriétaire --}}
    <h3 class="text-base font-semibold text-neutral-900">Propriétaire</h3>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Prénom <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[owner_first_name]" value="{{ $val('owner_first_name') }}" maxlength="100" class="{{ $input }}">
            @error('kyc.owner_first_name')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Nom <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[owner_last_name]" value="{{ $val('owner_last_name') }}" maxlength="100" class="{{ $input }}">
            @error('kyc.owner_last_name')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Sexe <span class="text-red-500">*</span></label>
            <select name="kyc[owner_sex]" class="{{ $input }}">
                <option value="">Choisir</option>
                <option value="M" @selected($val('owner_sex') === 'M')>Homme</option>
                <option value="F" @selected($val('owner_sex') === 'F')>Femme</option>
            </select>
            @error('kyc.owner_sex')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Date de naissance <span class="text-red-500">*</span></label>
            <input type="date" name="kyc[owner_birth_date]" value="{{ $val('owner_birth_date') }}" max="{{ now()->subYears(18)->toDateString() }}" class="{{ $input }}">
            @error('kyc.owner_birth_date')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Lieu de naissance <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[owner_birth_place]" value="{{ $val('owner_birth_place') }}" maxlength="255" placeholder="Ex : Daloa" class="{{ $input }}">
            @error('kyc.owner_birth_place')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Nationalité <span class="text-red-500">*</span></label>
            <select name="kyc[owner_nationality]" class="{{ $input }}">
                @foreach($countries as $code => $name)
                    <option value="{{ $code }}" @selected($val('owner_nationality', 'CIV') === $code)>{{ $name }}</option>
                @endforeach
            </select>
            @error('kyc.owner_nationality')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Pays de résidence <span class="text-red-500">*</span></label>
            <select name="kyc[owner_country_of_residence]" class="{{ $input }}">
                @foreach($countries as $code => $name)
                    <option value="{{ $code }}" @selected($val('owner_country_of_residence', 'CIV') === $code)>{{ $name }}</option>
                @endforeach
            </select>
            @error('kyc.owner_country_of_residence')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Ville de résidence <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[owner_city]" value="{{ $val('owner_city', $restaurant->city ?? '') }}" maxlength="255" class="{{ $input }}">
            @error('kyc.owner_city')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Commune / quartier <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[owner_municipality]" value="{{ $val('owner_municipality') }}" maxlength="255" class="{{ $input }}">
            @error('kyc.owner_municipality')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-neutral-700 mb-2">Adresse du propriétaire <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[owner_address]" value="{{ $val('owner_address') }}" maxlength="255" class="{{ $input }}">
            @error('kyc.owner_address')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
    </div>

    {{-- Commerce --}}
    <h3 class="text-base font-semibold text-neutral-900 pt-2">Commerce</h3>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Catégorie d'activité <span class="text-red-500">*</span></label>
            <template x-if="activities.length">
                <select name="kyc[business_category]" x-model="category" @change="activity = ''" class="{{ $input }}">
                    <option value="">Choisir</option>
                    <template x-for="c in activities" :key="c.id"><option :value="c.id" x-text="c.name" :selected="c.id === category"></option></template>
                </select>
            </template>
            <template x-if="!activities.length">
                <input type="text" name="kyc[business_category]" x-model="category" maxlength="255" placeholder="Ex : retail" class="{{ $input }}">
            </template>
            @error('kyc.business_category')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Activité <span class="text-red-500">*</span></label>
            <template x-if="activities.length">
                <select name="kyc[business_category_activity]" x-model="activity" class="{{ $input }}" :disabled="!category">
                    <option value="">Choisir</option>
                    <template x-for="a in activityOptions" :key="a.id"><option :value="a.id" x-text="a.name" :selected="a.id === activity"></option></template>
                </select>
            </template>
            <template x-if="!activities.length">
                <input type="text" name="kyc[business_category_activity]" x-model="activity" maxlength="255" class="{{ $input }}">
            </template>
            @error('kyc.business_category_activity')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Ville du commerce <span class="text-red-500">*</span></label>
            <template x-if="locations.length">
                <select name="kyc[business_city]" x-model="city" @change="municipality = ''" class="{{ $input }}">
                    <option value="">Choisir</option>
                    <template x-for="c in locations" :key="c.id"><option :value="c.id" x-text="c.name" :selected="c.id === city"></option></template>
                </select>
            </template>
            <template x-if="!locations.length">
                <input type="text" name="kyc[business_city]" x-model="city" maxlength="255" class="{{ $input }}">
            </template>
            @error('kyc.business_city')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">Commune du commerce <span class="text-red-500">*</span></label>
            <template x-if="locations.length">
                <select name="kyc[business_municipality]" x-model="municipality" class="{{ $input }}" :disabled="!city">
                    <option value="">Choisir</option>
                    <template x-for="m in municipalityOptions" :key="m.id"><option :value="m.id" x-text="m.name" :selected="m.id === municipality"></option></template>
                </select>
            </template>
            <template x-if="!locations.length">
                <input type="text" name="kyc[business_municipality]" x-model="municipality" maxlength="255" class="{{ $input }}">
            </template>
            @error('kyc.business_municipality')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-neutral-700 mb-2">Adresse du commerce <span class="text-red-500">*</span></label>
            <input type="text" name="kyc[business_address]" value="{{ $val('business_address', $restaurant->address ?? '') }}" maxlength="255" class="{{ $input }}">
            @error('kyc.business_address')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-neutral-700 mb-2">Chiffre d'affaires mensuel estimé <span class="text-red-500">*</span></label>
            <select name="kyc[revenue_range]" class="{{ $input }}">
                <option value="">Choisir</option>
                @foreach($revenueRanges as $key => [$low, $high, $label])
                    <option value="{{ $key }}" @selected(old('kyc.revenue_range', $currentRange) === $key)>{{ $label }}</option>
                @endforeach
            </select>
            @error('kyc.revenue_range')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
    </div>
</div>
