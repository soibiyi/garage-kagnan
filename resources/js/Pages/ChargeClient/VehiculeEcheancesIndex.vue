<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';

const props = defineProps({
    vehicules: { type: Object, required: true },
    filtres: { type: Object, required: true },
});

const estSecretaire = usePage().props.auth.user?.role === 'secretaire';

const typesEcheance = [
    { champ: 'expiration_assurance', libelle: 'Assurance' },
    { champ: 'expiration_sicta', libelle: 'Visite technique (SICTA)' },
];
const recherche = ref(props.filtres.search || '');
const dates = reactive({});
const kilometragesVidange = reactive({});
const enregistrement = reactive({});
const exportModal = ref(false);
const exportFiltres = reactive({
    statut: 'tous',
    date_debut: '',
    date_fin: '',
});
const erreurExport = ref('');

const ouvrirExport = () => {
    erreurExport.value = '';
    exportModal.value = true;
};

const extraireVehicules = () => {
    if (exportFiltres.date_debut && exportFiltres.date_fin
        && exportFiltres.date_fin < exportFiltres.date_debut) {
        erreurExport.value = 'La date de fin doit être égale ou postérieure à la date de début.';
        return;
    }

    erreurExport.value = '';
    const params = new URLSearchParams();
    params.set('statut', exportFiltres.statut);
    if (recherche.value) params.set('search', recherche.value);
    if (exportFiltres.date_debut) params.set('date_debut', exportFiltres.date_debut);
    if (exportFiltres.date_fin) params.set('date_fin', exportFiltres.date_fin);

    exportModal.value = false;
    window.location.href = `${route('charge_client.vehicules.echeances.export')}?${params.toString()}`;
};

const cle = (vehiculeId, champ) => `${vehiculeId}-${champ}`;

const kilometrageInitial = (vehicule) => Math.max(
    Number(vehicule.kilometrage || 0),
    Number(vehicule.interventions_max_kilometrage || 0),
    Number(vehicule.kilometrage_derniere_vidange || 0)
);

function initialiserDates(vehicules) {
    vehicules.forEach((vehicule) => {
        typesEcheance.forEach(({ champ }) => {
            dates[cle(vehicule.id, champ)] = vehicule[champ] || '';
        });
        kilometragesVidange[vehicule.id] = {
            actuel: vehicule.kilometrage_actuel ?? kilometrageInitial(vehicule),
            derniere: vehicule.kilometrage_derniere_vidange ?? '',
            prochaine: vehicule.kilometrage_prochaine_vidange ?? '',
        };
    });
}

initialiserDates(props.vehicules.data);
watch(() => props.vehicules.data, initialiserDates);

const nombreVehicules = computed(() => props.vehicules.total || 0);
const estEcheanceSelectionnee = (vehicule, champ) =>
    Number(props.filtres.vehicule) === Number(vehicule.id) && props.filtres.type === champ;

function joursAvant(date) {
    if (!date) return null;
    const [annee, mois, jour] = String(date).slice(0, 10).split('-').map(Number);
    if (!annee || !mois || !jour) return null;
    const maintenant = new Date();
    const aujourdHuiUtc = Date.UTC(maintenant.getFullYear(), maintenant.getMonth(), maintenant.getDate());
    return Math.round((Date.UTC(annee, mois - 1, jour) - aujourdHuiUtc) / 86400000);
}

function statutEcheance(date) {
    const jours = joursAvant(date);
    if (jours === null) return { texte: 'Date non renseignée', classe: 'bg-slate-100 text-slate-600' };
    if (jours < 0) return { texte: `Expirée depuis ${Math.abs(jours)} jour${jours < -1 ? 's' : ''}`, classe: 'bg-red-100 text-red-700' };
    if (jours === 0) return { texte: 'Expire aujourd’hui', classe: 'bg-red-100 text-red-700' };
    if (jours <= 5) return { texte: `Expire dans ${jours} jour${jours > 1 ? 's' : ''}`, classe: 'bg-amber-100 text-amber-800' };
    return { texte: 'À jour', classe: 'bg-emerald-100 text-emerald-700' };
}

function rechercher() {
    router.get(route('charge_client.vehicules.echeances.index'), {
        search: recherche.value || undefined,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function mettreAJour(vehicule, champ) {
    const cleDate = cle(vehicule.id, champ);
    enregistrement[cleDate] = true;
    router.patch(route('charge_client.vehicules.echeances.update', vehicule.id), {
        [champ]: dates[cleDate] || null,
    }, {
        preserveScroll: true,
        onFinish: () => {
            enregistrement[cleDate] = false;
        },
    });
}

const kilometrageActuel = (vehicule) => Number(
    vehicule.kilometrage_actuel ?? kilometrageInitial(vehicule)
);

const statutVidange = (vehicule) => {
    const prochaine = vehicule.kilometrage_prochaine_vidange;
    if (prochaine === null || prochaine === '') {
        return { texte: 'Kilométrage de prochaine vidange non renseigné', couleur: 'bg-slate-100 text-slate-600' };
    }

    const restant = Number(prochaine) - kilometrageActuel(vehicule);
    const couleur = restant <= 100
        ? 'bg-red-100 text-red-800'
        : restant <= 200
            ? 'bg-orange-100 text-orange-800'
            : restant <= 300
                ? 'bg-amber-100 text-amber-800'
                : 'bg-emerald-100 text-emerald-800';

    return {
        couleur,
        texte: restant < 0
            ? `Vidange dépassée de ${Math.abs(restant).toLocaleString()} km`
            : `${restant.toLocaleString()} km avant la prochaine vidange`,
    };
};

function mettreAJourVidange(vehicule) {
    const enregistrementVidange = cle(vehicule.id, 'vidange');
    const kilometrages = kilometragesVidange[vehicule.id];
    enregistrement[enregistrementVidange] = true;
    router.patch(route('charge_client.vehicules.echeances.update', vehicule.id), {
        kilometrage_actuel: kilometrages.actuel === '' ? null : Number(kilometrages.actuel),
        kilometrage_derniere_vidange: kilometrages.derniere === '' ? null : Number(kilometrages.derniere),
        kilometrage_prochaine_vidange: kilometrages.prochaine === '' ? null : Number(kilometrages.prochaine),
    }, {
        preserveScroll: true,
        onFinish: () => {
            enregistrement[enregistrementVidange] = false;
        },
    });
}

onMounted(() => {
    if (!props.filtres.vehicule || !props.filtres.type) return;
    nextTick(() => {
        document.getElementById(`echeance-${props.filtres.vehicule}-${props.filtres.type}`)
            ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
});
</script>

<template>
    <Head title="Échéances des véhicules" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-black text-[#0B0F19]">Échéances des véhicules</h1>
                    <p class="mt-1 text-sm text-gray-500">Assurances, visites techniques et vidanges à suivre.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link
                        v-if="filtres.vehicule"
                        :href="route('charge_client.vehicules.echeances.index')"
                        class="rounded-lg border border-gray-200 px-3 py-2 text-xs font-bold text-gray-700 hover:bg-gray-50"
                    >
                        Voir tous les véhicules
                    </Link>
                    <button
                        v-if="!estSecretaire"
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-700"
                        @click="ouvrirExport"
                    >
                        <i class="fa-solid fa-file-excel" aria-hidden="true"></i>
                        Extraire
                    </button>
                    <Link
                        :href="route('dashboard')"
                        class="inline-flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-xs font-bold text-gray-700 hover:bg-gray-50"
                    >
                        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                        Retour au tableau de bord
                    </Link>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6 lg:px-8">
            <form class="flex flex-col gap-3 sm:flex-row" @submit.prevent="rechercher">
                <input
                    v-model="recherche"
                    type="search"
                    placeholder="Rechercher une immatriculation, un véhicule ou un client"
                    class="min-h-11 flex-1 rounded-xl border-gray-200 text-sm focus:border-[#E11D48] focus:ring-[#E11D48]"
                />
                <button type="submit" class="rounded-xl bg-[#0B0F19] px-5 py-2.5 text-sm font-bold text-white hover:bg-gray-800">
                    Rechercher
                </button>
            </form>

            <div class="text-sm font-semibold text-gray-500">
                {{ nombreVehicules }} véhicule{{ nombreVehicules > 1 ? 's' : '' }}
            </div>

            <div v-if="!vehicules.data.length" class="rounded-2xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">
                Aucun véhicule ne correspond à cette recherche.
            </div>

            <article
                v-for="vehicule in vehicules.data"
                :key="vehicule.id"
                class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm"
            >
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 bg-slate-50 px-5 py-4">
                    <div>
                        <p class="font-mono text-sm font-black uppercase text-[#E11D48]">{{ vehicule.immatriculation || 'Immatriculation non renseignée' }}</p>
                        <p class="mt-0.5 text-sm font-bold text-[#0B0F19]">
                            {{ vehicule.marque }} {{ vehicule.modele }}
                            <span class="font-normal text-gray-500">· {{ vehicule.client?.prenom }} {{ vehicule.client?.nom }}</span>
                        </p>
                    </div>
                    <Link
                        :href="route('charge_client.vehicules.show', vehicule.id)"
                        class="text-xs font-bold text-[#E11D48] hover:underline"
                    >
                        Ouvrir la fiche
                    </Link>
                </div>

                <div class="grid gap-4 p-5 lg:grid-cols-3">
                    <section
                        v-for="type in typesEcheance"
                        :id="`echeance-${vehicule.id}-${type.champ}`"
                        :key="type.champ"
                        class="rounded-xl border border-gray-200 p-4"
                        :class="estEcheanceSelectionnee(vehicule, type.champ) ? 'ring-2 ring-amber-400' : ''"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-sm font-extrabold text-[#0B0F19]">{{ type.libelle }}</h2>
                            <span class="rounded-full px-2.5 py-1 text-[11px] font-bold" :class="statutEcheance(vehicule[type.champ]).classe">
                                {{ statutEcheance(vehicule[type.champ]).texte }}
                            </span>
                        </div>
                        <form class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-end" @submit.prevent="mettreAJour(vehicule, type.champ)">
                            <label class="flex-1 text-xs font-semibold text-gray-600">
                                Date d’expiration
                                <input
                                    v-model="dates[cle(vehicule.id, type.champ)]"
                                    type="date"
                                    class="mt-1 min-h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#E11D48] focus:ring-[#E11D48]"
                                />
                            </label>
                            <button
                                type="submit"
                                :disabled="enregistrement[cle(vehicule.id, type.champ)]"
                                class="min-h-10 rounded-lg bg-emerald-600 px-4 text-xs font-bold text-white hover:bg-emerald-700 disabled:opacity-50"
                            >
                                {{ enregistrement[cle(vehicule.id, type.champ)] ? 'Enregistrement...' : 'Mettre à jour' }}
                            </button>
                        </form>
                    </section>
                    <section
                        :id="`echeance-${vehicule.id}-vidange`"
                        class="rounded-xl border border-gray-200 p-4"
                        :class="estEcheanceSelectionnee(vehicule, 'vidange') ? 'ring-2 ring-amber-400' : ''"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-sm font-extrabold text-[#0B0F19]">Vidange</h2>
                            <span class="rounded-full px-2.5 py-1 text-[11px] font-bold" :class="statutVidange(vehicule).couleur">
                                {{ statutVidange(vehicule).texte }}
                            </span>
                        </div>
                        <form class="mt-4 flex flex-col gap-3" @submit.prevent="mettreAJourVidange(vehicule)">
                            <label class="text-xs font-semibold text-gray-600">
                                Kilométrage actuel
                                <input
                                    v-model.number="kilometragesVidange[vehicule.id].actuel"
                                    type="number"
                                    min="0"
                                    step="1"
                                    class="mt-1 min-h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#E11D48] focus:ring-[#E11D48]"
                                />
                            </label>
                            <label class="text-xs font-semibold text-gray-600">
                                Kilométrage lors de la dernière vidange
                                <input
                                    v-model.number="kilometragesVidange[vehicule.id].derniere"
                                    type="number"
                                    min="0"
                                    step="1"
                                    class="mt-1 min-h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#E11D48] focus:ring-[#E11D48]"
                                />
                            </label>
                            <label class="text-xs font-semibold text-gray-600">
                                Kilométrage de la prochaine vidange
                                <input
                                    v-model.number="kilometragesVidange[vehicule.id].prochaine"
                                    type="number"
                                    min="0"
                                    step="1"
                                    class="mt-1 min-h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#E11D48] focus:ring-[#E11D48]"
                                />
                            </label>
                            <button
                                type="submit"
                                :disabled="enregistrement[cle(vehicule.id, 'vidange')]"
                                class="min-h-10 rounded-lg bg-emerald-600 px-4 text-xs font-bold text-white hover:bg-emerald-700 disabled:opacity-50"
                            >
                                {{ enregistrement[cle(vehicule.id, 'vidange')] ? 'Enregistrement...' : 'Mettre à jour la vidange' }}
                            </button>
                        </form>
                    </section>
                </div>
            </article>

            <div v-if="vehicules.last_page > 1" class="flex items-center justify-between">
                <Link
                    v-if="vehicules.prev_page_url"
                    :href="vehicules.prev_page_url"
                    class="rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                >
                    Précédent
                </Link>
                <span v-else></span>
                <span class="text-xs font-semibold text-gray-500">Page {{ vehicules.current_page }} sur {{ vehicules.last_page }}</span>
                <Link
                    v-if="vehicules.next_page_url"
                    :href="vehicules.next_page_url"
                    class="rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                >
                    Suivant
                </Link>
                <span v-else></span>
            </div>
        </div>

        <Teleport to="body">
            <div v-if="exportModal" class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="titre-extraction">
                <button type="button" class="absolute inset-0 bg-slate-950/50" aria-label="Fermer" @click="exportModal = false"></button>
                <div class="relative w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl sm:p-6">
                    <div class="mb-5 flex items-start justify-between gap-4">
                        <div>
                            <p class="text-[11px] font-bold uppercase tracking-wider text-emerald-700">Extraction Excel</p>
                            <h2 id="titre-extraction" class="mt-1 text-lg font-black text-[#0B0F19]">Extraire les échéances</h2>
                        </div>
                        <button type="button" class="grid h-9 w-9 place-items-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-700" aria-label="Fermer" @click="exportModal = false">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                        </button>
                    </div>

                    <div class="space-y-4">
                        <label class="block text-xs font-bold text-gray-700">
                            Statut
                            <select v-model="exportFiltres.statut" class="mt-1 min-h-11 w-full rounded-xl border-gray-200 text-sm focus:border-emerald-600 focus:ring-emerald-600">
                                <option value="tous">Tous les statuts</option>
                                <option value="expiration_assurance">Assurance</option>
                                <option value="expiration_sicta">Visite technique (SICTA)</option>
                                <option value="vidange">Vidange</option>
                            </select>
                        </label>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label class="block text-xs font-bold text-gray-700">
                                Date de début
                                <input v-model="exportFiltres.date_debut" type="date" class="mt-1 min-h-11 w-full rounded-xl border-gray-200 text-sm focus:border-emerald-600 focus:ring-emerald-600" />
                            </label>
                            <label class="block text-xs font-bold text-gray-700">
                                Date de fin
                                <input v-model="exportFiltres.date_fin" type="date" class="mt-1 min-h-11 w-full rounded-xl border-gray-200 text-sm focus:border-emerald-600 focus:ring-emerald-600" />
                            </label>
                        </div>

                        <p v-if="erreurExport" class="rounded-lg bg-red-50 px-3 py-2 text-xs font-bold text-red-700" role="alert">
                            {{ erreurExport }}
                        </p>
                    </div>

                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" class="rounded-lg border border-gray-200 px-4 py-2.5 text-xs font-bold text-gray-700 hover:bg-gray-50" @click="exportModal = false">
                            Annuler
                        </button>
                        <button type="button" class="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-emerald-700" @click="extraireVehicules">
                            <i class="fa-solid fa-download" aria-hidden="true"></i>
                            Extraire en Excel
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>
