<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage, router } from '@inertiajs/vue3';
import { computed, ref, watch, onMounted, onUnmounted } from 'vue';

const props = defineProps({
    dossiers: {
        type: [Array, Object],
        default: () => [],
    },
    filters: Object,
});

const page = usePage();
const dossiersListe = computed(() =>
    Array.isArray(props.dossiers) ? props.dossiers : (props.dossiers?.data || [])
);
const pagination = computed(() =>
    Array.isArray(props.dossiers) ? null : props.dossiers
);

// ─────────────────────────────────────────────
// RECHERCHE
// ─────────────────────────────────────────────
const search = ref(props.filters?.search || '');

watch(search, (value) => {
    router.get(
        route('administration.factures.index'),
        { search: value, onglet: onglet.value },
        { preserveState: true, replace: true }
    );
});

// ─────────────────────────────────────────────
// HELPERS PAIEMENT & TYPE
// ─────────────────────────────────────────────
const resteAPayer = (dossier) => Number(dossier.resume_paiement?.reste ?? 0);

const estSolde = (dossier) => Boolean(dossier.resume_paiement?.soldee);

// Badge du statut du dossier (livré, annulé, ou autre statut d'un dossier déjà facturé)
const badgeStatut = (statut) => {
    if (statut === 'livre') return { libelle: 'Livré', classe: 'bg-emerald-50 text-emerald-700 border-emerald-200' };
    if (statut === 'annule') return { libelle: 'Annulé', classe: 'bg-gray-100 text-gray-600 border-gray-300' };
    return { libelle: (statut || 'inconnu').replace(/_/g, ' '), classe: 'bg-amber-50 text-amber-700 border-amber-200' };
};

// Vérifie si le dossier est un devis direct
const estDevisDirect = (dossier) => {
    return dossier.circuit === 'devis_direct' || dossier.type === 'devis_direct' || dossier.is_direct || !dossier.numero_ot;
};

// ─────────────────────────────────────────────
// FILTRES (Séparation stricte Normaux vs Devis Directs)
// ─────────────────────────────────────────────
const ongletInitial = new URLSearchParams((page.url || '').split('?')[1] || '').get('onglet');
const onglet = ref(
    ['soldes', 'temp'].includes(ongletInitial) ? ongletInitial : 'non_soldes'
);

const changerOnglet = (valeur) => {
    onglet.value = valeur;
    router.get(
        route('administration.factures.index'),
        { search: search.value, onglet: valeur },
        { preserveState: true, preserveScroll: true, replace: true }
    );
};

// Dossiers normaux non soldés (exclut les devis directs)
const dossiersNonSoldes = computed(() => dossiersListe.value.filter((d) => !estDevisDirect(d) && !estSolde(d)));

// Dossiers normaux soldés (exclut les devis directs)
const dossiersSoldes = computed(() => dossiersListe.value.filter((d) => !estDevisDirect(d) && estSolde(d)));

// Uniquement les devis directs (qu'ils soient soldés ou non)
const dossiersDevisDirects = computed(() => dossiersListe.value.filter((d) => estDevisDirect(d)));

const dossiersAffiches = computed(() => {
    if (onglet.value === 'soldes') return dossiersSoldes.value;
    if (onglet.value === 'temp') return dossiersDevisDirects.value;
    return dossiersNonSoldes.value;
});

// ─────────────────────────────────────────────
// SUPPRESSION (devis direct ou dossier de facturation)
// ─────────────────────────────────────────────
// Seul un administrateur supprime directement ; les autres envoient une demande motivée à l'administrateur
const estAdmin = computed(() => page.props.auth.user?.role === 'admin');

const supprimerDossier = (dossier) => {
    const identifiant = dossier.vehicule?.immatriculation || dossier.numero_ot || `#${dossier.id}`;
    const typeElement = estDevisDirect(dossier) ? 'devis direct' : 'dossier de facturation';
    let data = {};

    if (estAdmin.value) {
        if (!confirm(`Supprimer ce ${typeElement} (${identifiant}) ? Le dossier, le devis, la facture et tous les versements seront supprimés.`)) return;
    } else {
        const motif = window.prompt(`Demande de suppression du ${typeElement} (${identifiant}).\nUn administrateur devra la valider.\n\nMotif de la suppression :`);
        if (motif === null) return;
        if (motif.trim().length < 5) {
            window.alert('Indiquez le motif de la suppression (au moins 5 caractères).');
            return;
        }
        data = { motif: motif.trim() };
    }

    router.delete(route('administration.factures.destroy', dossier.id), {
        data,
        preserveScroll: true,
        onSuccess: () => {
            notification.value = estAdmin.value
                ? `Le ${typeElement} (${identifiant}) a été supprimé.`
                : `Demande de suppression du ${typeElement} (${identifiant}) envoyée à l'administrateur.`;
            clearTimeout(notifTimer);
            notifTimer = setTimeout(() => (notification.value = null), 5000);
        },
    });
};

// ─────────────────────────────────────────────
// ACTUALISATION AUTOMATIQUE
// ─────────────────────────────────────────────
const REFRESH_INTERVAL = 4000;
let refreshTimer = null;
let rechargementEnCours = false;

const actualiser = () => {
    if (document.hidden || rechargementEnCours) return;

    rechargementEnCours = true;
    router.reload({
        only: ['dossiers'],
        preserveScroll: true,
        preserveState: true,
        onFinish: () => {
            rechargementEnCours = false;
        },
    });
};

const onVisibilityChange = () => {
    if (!document.hidden) actualiser();
};

onMounted(() => {
    refreshTimer = setInterval(actualiser, REFRESH_INTERVAL);
    document.addEventListener('visibilitychange', onVisibilityChange);
    window.addEventListener('focus', actualiser);
});

onUnmounted(() => {
    clearInterval(refreshTimer);
    clearTimeout(notifTimer);
    document.removeEventListener('visibilitychange', onVisibilityChange);
    window.removeEventListener('focus', actualiser);
});

// ─────────────────────────────────────────────
// NOTIFICATION
// ─────────────────────────────────────────────
const notification = ref(null);
let notifTimer = null;

watch(
    dossiersListe,
    (nouveaux, anciens) => {
        if (!nouveaux || !anciens) return;

        const idsNonSoldesAvant = new Set(
            anciens.filter((d) => !estDevisDirect(d) && !estSolde(d)).map((d) => d.id)
        );
        const nouvellementSoldes = nouveaux.filter(
            (d) => !estDevisDirect(d) && estSolde(d) && idsNonSoldesAvant.has(d.id)
        );

        if (nouvellementSoldes.length > 0) {
            const d = nouvellementSoldes[0];
            const ot = d.numero_ot || d.vehicule?.immatriculation || '';
            notification.value =
                nouvellementSoldes.length === 1
                    ? `Le dossier ${ot} vient d'être soldé et a été déplacé dans « Soldées ».`
                    : `${nouvellementSoldes.length} dossiers viennent d'être soldés et ont été déplacés dans « Soldées ».`;

            clearTimeout(notifTimer);
            notifTimer = setTimeout(() => (notification.value = null), 6000);
        }
    }
);

// ─────────────────────────────────────────────
// NAVIGATION
// ─────────────────────────────────────────────
const isMecanicien = computed(() => {
    const user = page.props.auth?.user;
    return user?.role === 'mecanicien' || user?.roles?.some((r) => r.name === 'mecanicien');
});

const backUrl = computed(() => {
    if (isMecanicien.value) {
        return route('mecanicien.index');
    }
    return route('dashboard');
});

const backText = computed(() => {
    return isMecanicien.value
        ? '← Retour à mon atelier'
        : '← Retour au tableau de bord';
});
</script>

<template>
    <Head title="Facturation & Encaissements" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                <div>
                    <h2 class="text-xl font-bold tracking-tight text-gray-900 flex items-center gap-2">
                        <i class="fa-solid fa-file-invoice-dollar text-[#E11D48]"></i>
                        <span>Facturation & Encaissements</span>
                    </h2>
                    <p class="text-xs text-gray-500 mt-1">
                        Gestion des factures et encaissements des dossiers d'atelier et devis directs.
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <!-- BOUTON D'EXPORTATION NATIF VERS EXCEL -->
                    <a
                        :href="route('administration.factures.export')"
                        class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-xl transition inline-flex items-center gap-2 shadow-xs"
                    >
                        <i class="fa-solid fa-file-excel"></i>
                        <span>Exporter le tableau</span>
                    </a>

                    <Link
                        :href="backUrl"
                        class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold rounded-xl transition"
                    >
                        {{ backText }}
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-8 bg-white min-h-screen text-gray-900">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

                <!-- NOTIFICATION -->
                <transition
                    enter-active-class="transition duration-300"
                    enter-from-class="opacity-0 -translate-y-2"
                    leave-active-class="transition duration-200"
                    leave-to-class="opacity-0"
                >
                    <div
                        v-if="notification"
                        class="flex items-center justify-between gap-3 px-4 py-3 bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold rounded-xl"
                    >
                        <span class="flex items-center gap-2">
                            <i class="fa-solid fa-circle-check"></i>
                            {{ notification }}
                        </span>
                        <button type="button" @click="notification = null" class="text-emerald-600 hover:text-emerald-800">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                </transition>

                <!-- BARRE DE RECHERCHE + FILTRES -->
                <div class="flex flex-col md:flex-row justify-between items-stretch md:items-center gap-4">
                    <div class="relative w-full md:w-80">
                        <span class="absolute inset-y-0 left-0 flex items-center pl-4 text-gray-400">
                            <i class="fa-solid fa-magnifying-glass text-xs"></i>
                        </span>
                        <input
                            type="text"
                            v-model="search"
                            placeholder="Rechercher par nom ou numéro d'OT..."
                            class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-medium text-gray-900 focus:outline-none focus:border-[#E11D48] transition shadow-xs"
                        />
                    </div>

                    <!-- BOUTONS DE FILTRES -->
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            @click="changerOnglet('non_soldes')"
                            :class="[
                                'inline-flex items-center gap-2 px-3.5 py-2.5 text-xs font-bold rounded-xl border transition',
                                onglet === 'non_soldes'
                                    ? 'bg-[#E11D48] text-white border-[#E11D48] shadow-sm'
                                    : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'
                            ]"
                        >
                            <i class="fa-solid fa-hourglass-half text-[11px]"></i>
                            <span>Non soldées</span>
                            <span
                                :class="[
                                    'px-1.5 py-0.5 rounded-md text-[10px] font-black',
                                    onglet === 'non_soldes' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-600'
                                ]"
                            >{{ dossiersNonSoldes.length }}</span>
                        </button>

                        <button
                            type="button"
                            @click="changerOnglet('soldes')"
                            :class="[
                                'inline-flex items-center gap-2 px-3.5 py-2.5 text-xs font-bold rounded-xl border transition',
                                onglet === 'soldes'
                                    ? 'bg-emerald-600 text-white border-emerald-600 shadow-sm'
                                    : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'
                            ]"
                        >
                            <i class="fa-solid fa-circle-check text-[11px]"></i>
                            <span>Soldées</span>
                            <span
                                :class="[
                                    'px-1.5 py-0.5 rounded-md text-[10px] font-black',
                                    onglet === 'soldes' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-600'
                                ]"
                            >{{ dossiersSoldes.length }}</span>
                        </button>

                        <button
                            type="button"
                            @click="changerOnglet('temp')"
                            :class="[
                                'inline-flex items-center gap-2 px-3.5 py-2.5 text-xs font-bold rounded-xl border transition',
                                onglet === 'temp'
                                    ? 'bg-amber-600 text-white border-amber-600 shadow-sm'
                                    : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'
                            ]"
                        >
                            <i class="fa-solid fa-bolt text-[11px]"></i>
                            <span>Devis Directs</span>
                            <span
                                :class="[
                                    'px-1.5 py-0.5 rounded-md text-[10px] font-black',
                                    onglet === 'temp' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-600'
                                ]"
                            >{{ dossiersDevisDirects.length }}</span>
                        </button>
                    </div>
                </div>

                <div class="bg-white shadow-xl shadow-gray-200/50 rounded-2xl overflow-hidden border border-gray-100 p-6">

                    <div v-if="dossiersAffiches.length === 0" class="text-center py-16">
                        <div class="w-12 h-12 rounded-full bg-gray-50 border border-gray-200 flex items-center justify-center text-gray-400 mx-auto mb-3">
                            <i class="fa-solid fa-folder-closed text-xl"></i>
                        </div>
                        <h3 class="text-sm font-bold text-gray-900 uppercase tracking-wider">
                            <template v-if="onglet === 'temp'">Aucun devis direct enregistré</template>
                            <template v-else-if="onglet === 'soldes'">Aucune facture soldée</template>
                            <template v-else>Aucun dossier à facturer</template>
                        </h3>
                        <p class="text-xs text-gray-500 mt-1">Il n'y a pas de dossier correspondant à votre filtre.</p>
                    </div>

                    <div v-else class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-left text-xs align-middle">
                            <thead class="bg-gray-50/70 text-gray-500 uppercase tracking-wider text-[10px]">
                                <tr>
                                    <th class="px-6 py-3 font-semibold">N° Dossier / Véhicule</th>
                                    <th class="px-6 py-3 font-semibold">Client</th>
                                    <th class="px-6 py-3 font-semibold">OT</th>
                                    <th class="px-6 py-3 font-semibold text-right">Reste à payer</th>
                                    <th class="px-6 py-3 font-semibold text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200/60">
                                <tr v-for="dossier in dossiersAffiches" :key="dossier.id" class="hover:bg-gray-50/80 transition-colors">
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="font-bold text-gray-900 flex items-center gap-2 uppercase">
                                            <i class="fa-solid fa-car text-gray-400 text-[11px]"></i>
                                            <span>{{ dossier.vehicule?.marque }} {{ dossier.vehicule?.modele }}</span>
                                        </div>
                                        <span class="font-mono text-[11px] text-[#E11D48] mt-0.5 block">
                                            Immat: {{ dossier.vehicule?.immatriculation }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-gray-600 font-medium">
                                        {{ dossier.vehicule?.client?.nom || '' }} {{ dossier.vehicule?.client?.prenom || dossier.vehicule?.client?.name || 'N/A' }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="px-2.5 py-1 inline-flex text-[11px] font-semibold rounded-md bg-blue-50 text-blue-700 border border-blue-200">
                                            {{ dossier.numero_ot ? `OT: ${dossier.numero_ot}` : (estDevisDirect(dossier) ? 'Devis Direct' : 'Sans OT') }}
                                        </span>
                                        <span
                                            v-if="dossier.statut !== 'accepte'"
                                            class="ml-1.5 px-2.5 py-1 inline-flex text-[11px] font-semibold rounded-md border"
                                            :class="badgeStatut(dossier.statut).classe"
                                        >
                                            {{ badgeStatut(dossier.statut).libelle }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-right">
                                        <span
                                            v-if="estSolde(dossier)"
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 text-[11px] font-black uppercase tracking-wider rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200"
                                        >
                                            <i class="fa-solid fa-circle-check text-[10px]"></i>
                                            Soldé
                                        </span>
                                        <span v-else class="font-bold text-[#E11D48]">
                                            {{ resteAPayer(dossier).toLocaleString() }} F
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-right">
                                        <div class="inline-flex items-center justify-end gap-2">
                                            <!-- Modifiable tant qu'aucun paiement n'a été enregistré ; ensuite par l'admin seulement -->
                                            <Link
                                                v-if="!dossier.a_paiement || estAdmin"
                                                :href="route('administration.devis.edit', dossier.id)"
                                                class="inline-flex items-center justify-center gap-1.5 h-9 px-4 w-40 font-bold uppercase tracking-wider rounded-lg shadow-sm transition text-[11px] shrink-0"
                                                :class="dossier.a_paiement
                                                    ? 'bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-300'
                                                    : 'bg-white hover:bg-gray-50 text-gray-700 border border-gray-300'"
                                                :title="dossier.a_paiement
                                                    ? 'Facture déjà payée en partie : ajouter ou retirer des éléments (réservé à l’administrateur)'
                                                    : 'Ajouter ou supprimer des lignes, cocher ou décocher les choix du client'"
                                            >
                                                <i class="fa-solid text-[10px]" :class="dossier.a_paiement ? 'fa-user-shield' : 'fa-pen'"></i>
                                                <span>Modifier</span>
                                            </Link>
                                            <span
                                                v-else
                                                class="inline-flex items-center justify-center gap-1.5 h-9 px-3 w-40 bg-gray-100 text-gray-500 border border-gray-200 font-bold uppercase tracking-wider rounded-lg text-[10px] whitespace-nowrap shrink-0"
                                                title="Un paiement a déjà été enregistré : ce devis ne peut plus être modifié"
                                            >
                                                <i class="fa-solid fa-lock text-[10px]"></i>
                                                <span>Paiement enregistré</span>
                                            </span>

                                            <div class="flex flex-wrap justify-end gap-1">
                                                <Link
                                                    v-for="option in dossier.paiements_par_devis"
                                                    :key="`${option.facture_id || 'new'}-${option.devis_id || 'legacy'}`"
                                                    :href="route('administration.factures.show', {
                                                        id: dossier.id,
                                                        devis_id: option.devis_id,
                                                        facture_id: option.facture_id,
                                                    })"
                                                    class="inline-flex items-center justify-center gap-1.5 min-h-9 px-3 bg-[#E11D48] hover:bg-rose-700 text-white font-bold tracking-wide rounded-lg shadow-sm transition text-[10px] shrink-0"
                                                >
                                                    <span>{{ option.label }} · {{ option.resume.reste > 0 ? 'Encaisser' : 'Soldé' }}</span>
                                                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                                                </Link>
                                            </div>

                                            <button
                                                type="button"
                                                @click="supprimerDossier(dossier)"
                                                :title="estAdmin
                                                    ? (estDevisDirect(dossier) ? 'Supprimer ce devis direct' : 'Supprimer ce dossier de facturation')
                                                    : (estDevisDirect(dossier) ? 'Demander la suppression de ce devis direct' : 'Demander la suppression de ce dossier de facturation')"
                                                class="inline-flex items-center justify-center h-9 w-9 bg-red-50 hover:bg-red-100 text-red-600 rounded-lg transition border border-red-200 shrink-0"
                                            >
                                                <i class="fa-solid fa-trash-can text-xs"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-if="pagination && pagination.last_page > 1"
                        class="mt-5 flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <p class="text-xs font-medium text-gray-500">
                            Affichage de {{ pagination.from }} à {{ pagination.to }} sur {{ pagination.total }} dossiers
                        </p>
                        <nav class="flex flex-wrap items-center gap-1" aria-label="Pagination des factures">
                            <template v-for="lien in pagination.links" :key="lien.label">
                                <Link
                                    v-if="lien.url"
                                    :href="lien.url"
                                    preserve-scroll
                                    class="min-w-9 rounded-lg border px-3 py-2 text-center text-xs font-bold transition"
                                    :class="lien.active
                                        ? 'border-[#E11D48] bg-[#E11D48] text-white'
                                        : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'"
                                >
                                    {{ lien.label.includes('Previous') ? 'Précédent' : lien.label.includes('Next') ? 'Suivant' : lien.label }}
                                </Link>
                                <span
                                    v-else
                                    class="min-w-9 rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 text-center text-xs font-semibold text-gray-400"
                                >
                                    {{ lien.label.includes('Previous') ? 'Précédent' : lien.label.includes('Next') ? 'Suivant' : lien.label }}
                                </span>
                            </template>
                        </nav>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>