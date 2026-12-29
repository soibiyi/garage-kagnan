<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    demandes: { type: Array, default: () => [] },
});

const selections = ref({});
const enCours = ref(null);
const enAttente = computed(() => props.demandes.filter((d) => d.status === 'en_attente'));
const traitees = computed(() => props.demandes.filter((d) => d.status !== 'en_attente'));

const verifier = (demande) => {
    const clientId = selections.value[demande.id];
    if (!clientId) return;
    enCours.value = demande.id;
    router.post(route('superadmin.recuperations-mot-de-passe.verifier', demande.id), {
        client_id: clientId,
    }, {
        preserveScroll: true,
        onFinish: () => { enCours.value = null; },
    });
};

const rejeter = (demande) => {
    const reason = window.prompt('Motif du rejet (facultatif) :');
    if (reason === null) return;
    enCours.value = demande.id;
    router.post(route('superadmin.recuperations-mot-de-passe.rejeter', demande.id), {
        reason,
    }, {
        preserveScroll: true,
        onFinish: () => { enCours.value = null; },
    });
};

const date = (valeur) => valeur
    ? new Date(valeur).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })
    : '';
</script>

<template>
    <Head title="Récupérations de mots de passe" />
    <AuthenticatedLayout>
        <main class="mx-auto max-w-6xl px-4 py-8 sm:px-6">
            <header class="mb-8">
                <p class="text-xs font-black uppercase tracking-[0.18em] text-[#E11D48]">Super administrateur</p>
                <h1 class="mt-2 text-3xl font-black text-[#0B0F19]">Demandes de mot de passe oublié</h1>
                <p class="mt-2 max-w-3xl text-sm text-gray-600">Comparez les informations envoyées par le client avec les dossiers existants. Après vérification, le chargé client concerné reçoit une instruction pour générer un nouveau mot de passe provisoire.</p>
            </header>

            <section aria-labelledby="titre-attente">
                <h2 id="titre-attente" class="mb-4 text-xl font-black text-[#0B0F19]">
                    À vérifier <span class="text-sm text-gray-500">({{ enAttente.length }})</span>
                </h2>

                <div v-if="!enAttente.length" class="rounded-2xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500">
                    Aucune demande en attente.
                </div>

                <article v-for="demande in enAttente" :key="demande.id" class="mb-5 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-black text-[#0B0F19]">{{ demande.prenom }} {{ demande.nom }}</h3>
                            <p class="mt-1 text-xs font-semibold text-gray-500">Reçue le {{ date(demande.created_at) }} · Siège {{ demande.siege }}</p>
                        </div>
                        <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">En attente</span>
                    </div>

                    <dl class="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <div><dt class="text-xs font-bold uppercase text-gray-500">Téléphone</dt><dd class="mt-1 text-sm font-semibold">{{ demande.telephone }}</dd></div>
                        <div><dt class="text-xs font-bold uppercase text-gray-500">Email</dt><dd class="mt-1 text-sm font-semibold">{{ demande.email || '—' }}</dd></div>
                        <div><dt class="text-xs font-bold uppercase text-gray-500">Identifiant client</dt><dd class="mt-1 text-sm font-semibold">{{ demande.identifiant_client || '—' }}</dd></div>
                        <div><dt class="text-xs font-bold uppercase text-gray-500">Marque</dt><dd class="mt-1 text-sm font-semibold">{{ demande.marque }}</dd></div>
                        <div><dt class="text-xs font-bold uppercase text-gray-500">Modèle</dt><dd class="mt-1 text-sm font-semibold">{{ demande.modele }}</dd></div>
                        <div><dt class="text-xs font-bold uppercase text-gray-500">Immatriculation</dt><dd class="mt-1 text-sm font-semibold">{{ demande.immatriculation }}</dd></div>
                    </dl>

                    <div class="mt-5 rounded-xl bg-gray-50 p-4">
                        <p class="text-sm font-black text-[#0B0F19]">Dossier correspondant</p>
                        <p class="mt-1 text-xs text-gray-500">Choisissez le client dont les informations correspondent exactement.</p>
                        <label class="mt-3 block text-xs font-bold text-gray-600">
                            Client trouvé
                            <select v-model="selections[demande.id]" class="mt-1 w-full rounded-xl border-gray-300 bg-white text-sm">
                                <option :value="undefined">Choisir un dossier</option>
                                <option v-for="suggestion in demande.suggestions" :key="suggestion.id" :value="suggestion.id">
                                    {{ suggestion.prenom }} {{ suggestion.nom }} · {{ suggestion.telephone }} · {{ suggestion.portal_identifier || 'sans identifiant' }}
                                </option>
                            </select>
                        </label>
                        <div v-if="demande.suggestions.length" class="mt-3 space-y-2">
                            <div v-for="suggestion in demande.suggestions" :key="`detail-${suggestion.id}`" class="rounded-lg border border-gray-200 bg-white p-3 text-xs text-gray-600">
                                <span class="font-black text-[#0B0F19]">{{ suggestion.prenom }} {{ suggestion.nom }}</span>
                                <span> · {{ suggestion.telephone }} · Siège {{ suggestion.siege || '—' }}</span>
                                <span v-for="vehicule in suggestion.vehicules" :key="`${suggestion.id}-${vehicule.immatriculation}`" class="block">
                                    Véhicule : {{ vehicule.marque }} {{ vehicule.modele }} · {{ vehicule.immatriculation }}
                                </span>
                            </div>
                        </div>
                        <p v-else class="mt-3 text-xs font-semibold text-rose-600">Aucun dossier correspondant automatiquement. Vérifiez les informations avant de rejeter.</p>
                    </div>

                    <div class="mt-5 flex flex-wrap gap-3">
                        <button type="button" class="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="!selections[demande.id] || enCours !== null" @click="verifier(demande)">
                            <i class="fa-solid fa-check mr-2"></i>Informations vérifiées
                        </button>
                        <button type="button" class="rounded-xl border border-rose-200 px-4 py-2 text-sm font-bold text-rose-700 disabled:opacity-50" :disabled="enCours !== null" @click="rejeter(demande)">
                            Rejeter
                        </button>
                    </div>
                </article>
            </section>

            <section v-if="traitees.length" class="mt-10" aria-labelledby="titre-traitees">
                <h2 id="titre-traitees" class="mb-4 text-xl font-black text-[#0B0F19]">Demandes traitées</h2>
                <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                    <div v-for="demande in traitees" :key="demande.id" class="border-b border-gray-100 p-4 last:border-0">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p class="text-sm font-black">{{ demande.prenom }} {{ demande.nom }}</p>
                                <p class="text-xs text-gray-500">{{ demande.immatriculation }} · {{ date(demande.verified_at) }}</p>
                            </div>
                            <span class="rounded-full px-3 py-1 text-xs font-bold" :class="demande.status === 'verifie' ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-700'">
                                {{ demande.status === 'verifie' ? 'Vérifiée' : 'Rejetée' }}
                            </span>
                        </div>
                        <p v-if="demande.rejection_reason" class="mt-2 text-xs text-gray-600">Motif : {{ demande.rejection_reason }}</p>
                    </div>
                </div>
            </section>
        </main>
    </AuthenticatedLayout>
</template>
