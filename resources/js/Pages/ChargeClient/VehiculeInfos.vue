<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import VehiculeEntete from '@/Components/VehiculeEntete.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import {
    faCar,
    faUser,
    faGasPump,
    faNoteSticky,
    faScrewdriverWrench,
    faCamera,
    faCheck,
    faXmark,
    faClipboardList,
    faTruckRampBox,
    faCircleCheck
} from '@fortawesome/free-solid-svg-icons';

const props = defineProps({
    vehicule: Object,
});

/* ------------------------------------------------------------------ */
/* Gestion dynamique du retour selon le rôle                          */
/* ------------------------------------------------------------------ */
const page = usePage();
const user = computed(() => page.props.auth?.user);

const hrefRetour = computed(() => {
    if (user.value?.role === 'admin') {
        // Redirige vers la liste des véhicules admin pour éviter l'erreur de route non définie
        return route('admin.users.index'); 
    }
    return route('charge_client.vehicules.show', props.vehicule.id);
});

/* ------------------------------------------------------------------ */
/* Action de livraison                                                */
/* ------------------------------------------------------------------ */
const enCoursDeLivraison = ref(false);
const enCoursAnnulation = ref(false);
const statutRetourLivraison = ref('');
const statutsAvantLivraison = [
    { value: 'reception', label: 'À la réception' },
    { value: 'en_essai', label: 'En essai' },
    { value: 'diagnostic', label: 'En diagnostic' },
    { value: 'devis', label: 'Devis en cours' },
    { value: 'atelier', label: 'En attente devis' },
    { value: 'en_cours', label: 'En réparation' },
    { value: 'attente_accord', label: 'Attente accord devis' },
    { value: 'accepte', label: 'Devis accepté' },
    { value: 'facture', label: 'Facturation' },
    { value: 'termine', label: 'Terminé' },
];

const marquerCommeLivre = () => {
    if (!fiche.value) return;
    if (confirm('Êtes-vous sûr de vouloir marquer ce véhicule comme livré ?')) {
        enCoursDeLivraison.value = true;
        router.patch(route('charge_client.vehicules.update-statut', fiche.value.id), {
            statut: 'livre',
        }, {
            onFinish: () => {
                enCoursDeLivraison.value = false;
            }
        });
    }
};

const annulerLivraison = () => {
    if (!fiche.value || fiche.value.statut !== 'livre') return;

    const statutRetour = fiche.value.statut_avant_livraison || statutRetourLivraison.value;
    if (!statutRetour) return;

    const libelleStatut = statutsAvantLivraison.find((statut) => statut.value === statutRetour)?.label
        || getStatutBadge(statutRetour).text;

    if (confirm(`Annuler la livraison et rétablir le statut « ${libelleStatut} » ?`)) {
        enCoursAnnulation.value = true;
        router.patch(route('charge_client.vehicules.annuler-livraison', fiche.value.id), {
            ...(fiche.value.statut_avant_livraison ? {} : { statut: statutRetour }),
        }, {
            onFinish: () => {
                enCoursAnnulation.value = false;
                statutRetourLivraison.value = '';
            }
        });
    }
};

/* ------------------------------------------------------------------ */
/* Fiche de réception affichée                                          */
/* ------------------------------------------------------------------ */
const receptions = computed(() =>
    [...(props.vehicule.interventions || [])].sort((a, b) => {
        const da = new Date(a.date_reception || 0);
        const db = new Date(b.date_reception || 0);
        return db - da || b.id - a.id;
    })
);

const receptionChoisie = ref(receptions.value[0]?.id ?? null);

const fiche = computed(() => receptions.value.find((r) => r.id === receptionChoisie.value) || null);

const documentActuel = computed(() => {
    if (!fiche.value) return null;
    if (fiche.value.facture) {
        const lignes = (fiche.value.devis?.lignes || []).filter((ligne) =>
            ligne.is_accepted === true || Number(ligne.is_accepted) === 1
        );
        return {
            type: 'facture',
            numero: fiche.value.facture.numero_facture,
            date: fiche.value.facture.date_facture,
            lignes,
        };
    }
    if (fiche.value.devis) {
        return {
            type: 'devis',
            numero: `D/1/ADMI/${fiche.value.devis.id}/${new Date(fiche.value.devis.created_at).getFullYear()}`,
            date: fiche.value.devis.created_at,
            lignes: fiche.value.devis.lignes || [],
        };
    }
    return null;
});

const totalDocument = computed(() => {
    const lignes = documentActuel.value?.lignes || [];
    const total = lignes.reduce((somme, ligne) => somme + Number(ligne.montant_ttc || 0), 0);
    return Math.round(total * 1.03);
});

/* ------------------------------------------------------------------ */
/* Utilitaires                                                         */
/* ------------------------------------------------------------------ */
const lireDate = (valeur) => {
    if (!valeur) return null;
    const [a, m, j] = String(valeur).slice(0, 10).split('-').map(Number);
    if (!a || !m || !j) return null;
    return new Date(a, m - 1, j);
};

const formatDateLongue = (date) =>
    date.toLocaleDateString('fr-FR', { day: '2-digit', month: 'long', year: 'numeric' });

const dateOuVide = (valeur, vide = 'Non renseignée') => {
    const date = lireDate(valeur);
    return date ? formatDateLongue(date) : vide;
};

const dateReception = (valeur) => {
    const date = valeur ? new Date(valeur) : null;
    return date && !isNaN(date) ? formatDateLongue(date) : 'date non renseignée';
};

const heureReception = (valeur) => {
    const date = valeur ? new Date(valeur) : null;
    return date && !isNaN(date)
        ? date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })
        : '';
};

const kilometrage = (valeur) =>
    valeur || valeur === 0 ? `${Number(valeur).toLocaleString('fr-FR')} km` : 'Non renseigné';

const getStatutBadge = (statut) => {
    const badges = {
        reception: { text: 'Sur le parc (réception)', classe: 'bg-blue-50 text-blue-700 ring-blue-200' },
        atelier: { text: 'En attente devis', classe: 'bg-amber-50 text-amber-700 ring-amber-200' },
        en_cours: { text: 'En réparation', classe: 'bg-purple-50 text-purple-700 ring-purple-200' },
        attente_accord: { text: 'Attente accord devis', classe: 'bg-[#E11D48]/10 text-[#E11D48] ring-[#E11D48]/25' },
        accepte: { text: 'Devis accepté', classe: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
        livre: { text: 'Véhicule livré', classe: 'bg-gray-900 text-white ring-gray-900' },
    };
    return badges[statut] || { text: statut || 'En cours', classe: 'bg-gray-100 text-gray-700 ring-gray-200' };
};

const imageUrl = (path) => {
    if (!path) return '';
    if (path.startsWith('http://') || path.startsWith('https://') || path.startsWith('blob:')) return path;
    if (path.startsWith('/storage/')) return path;
    if (path.startsWith('storage/')) return '/' + path;
    return `/storage/${path.replace(/^\/+/, '')}`;
};

const equipmentsList = [
    { key: 'allume_cigare', label: 'Allume-cigare' },
    { key: 'rk7', label: 'RK7 / Radio' },
    { key: 'rcd', label: 'RCD / Lecteur CD' },
    { key: 'essuie_glace_av', label: 'Essuie-glace AV' },
    { key: 'essuie_glace_ar', label: 'Essuie-glace AR' },
    { key: 'retro_ext_gauche', label: 'Rétro ext. gauche' },
    { key: 'retro_ext_droit', label: 'Rétro ext. droit' },
    { key: 'retro_int', label: 'Rétro intérieur' },
    { key: 'cric', label: 'Cric' },
    { key: 'manivelle', label: 'Manivelle' },
    { key: 'roue_secours', label: 'Roue de secours' },
    { key: 'trousse', label: 'Trousse à pharmacie' },
];

const photos = [
    { champ: 'photo_avant', label: 'Avant' },
    { champ: 'photo_arriere', label: 'Arrière' },
    { champ: 'photo_gauche', label: 'Gauche' },
    { champ: 'photo_droite', label: 'Droite' },
];

const photosSupplementaires = computed(() => {
    const brut = fiche.value?.photos_supplementaires;
    if (!brut) return [];
    if (Array.isArray(brut)) return brut.filter(Boolean);
    try {
        const decode = JSON.parse(brut);
        return Array.isArray(decode) ? decode.filter(Boolean) : [];
    } catch (e) {
        return [];
    }
});
</script>

<template>
    <Head title="Infos du véhicule — Garage Kagnan" />

    <AuthenticatedLayout>
        <template #header>
            <VehiculeEntete
                :vehicule="vehicule"
                :href="hrefRetour"
                libelle-retour="Retour"
                section="Infos du véhicule"
            />
        </template>

        <div class="min-h-screen bg-white py-8 sm:py-12">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">

                <!-- BANDEAU : FICHE DE RÉCEPTION ET BOUTON LIVRAISON -->
                <div
                    v-if="fiche"
                    class="flex flex-col gap-4 rounded-2xl border border-gray-200 bg-[#F8FAFC] p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5"
                >
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <h3 class="text-base font-black text-[#0B0F19]">
                                Fiche de réception, OT
                                <span class="text-[#E11D48]">{{ fiche.numero_ot || '#' + fiche.id }}</span>
                            </h3>
                            <span
                                class="inline-flex rounded-lg px-2.5 py-1 text-xs font-bold ring-1 ring-inset"
                                :class="getStatutBadge(fiche.statut).classe"
                            >
                                {{ getStatutBadge(fiche.statut).text }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs font-medium text-[#8A8D8F]">
                            Enregistré le {{ dateReception(fiche.date_reception) }}
                            <template v-if="heureReception(fiche.date_reception)">
                                à {{ heureReception(fiche.date_reception) }}
                            </template>
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-3 sm:justify-end">
                        <button
                            v-if="fiche.statut !== 'livre'"
                            type="button"
                            @click="marquerCommeLivre"
                            :disabled="enCoursDeLivraison"
                            class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white transition hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 disabled:opacity-50 shadow-sm"
                        >
                            <FontAwesomeIcon :icon="faTruckRampBox" class="text-xs" />
                            <span>{{ enCoursDeLivraison ? 'Mise à jour...' : 'Véhicule livré' }}</span>
                        </button>
                        <span
                            v-else
                            class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-700 ring-1 ring-emerald-200"
                        >
                            <FontAwesomeIcon :icon="faCircleCheck" class="text-xs" />
                            Véhicule livré
                        </span>
                        <template v-if="user?.role === 'admin' && fiche.statut === 'livre'">
                            <select
                                v-if="!fiche.statut_avant_livraison"
                                v-model="statutRetourLivraison"
                                aria-label="Statut à rétablir après annulation de la livraison"
                                class="min-h-10 rounded-xl border border-gray-200 bg-white px-3 text-xs font-semibold text-[#0B0F19] focus:border-[#E11D48] focus:outline-none focus:ring-2 focus:ring-[#E11D48]/10"
                            >
                                <option value="" disabled>Choisir le statut de retour</option>
                                <option v-for="statut in statutsAvantLivraison" :key="statut.value" :value="statut.value">
                                    {{ statut.label }}
                                </option>
                            </select>
                            <button
                                type="button"
                                @click="annulerLivraison"
                                :disabled="enCoursAnnulation || (!fiche.statut_avant_livraison && !statutRetourLivraison)"
                                class="inline-flex items-center gap-2 rounded-xl border border-amber-300 bg-white px-4 py-2 text-xs font-bold text-amber-800 shadow-sm transition hover:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-amber-500/20 disabled:opacity-50"
                            >
                                <FontAwesomeIcon :icon="faXmark" class="text-xs" />
                                <span>{{ enCoursAnnulation ? 'Annulation...' : 'Annuler la livraison' }}</span>
                            </button>
                        </template>

                        <div v-if="receptions.length > 1" class="sm:w-56">
                            <select
                                id="choix-reception"
                                v-model="receptionChoisie"
                                class="min-h-10 w-full rounded-xl border border-gray-200 bg-white px-3 text-xs font-semibold text-[#0B0F19] transition duration-200 focus:border-[#E11D48] focus:outline-none focus:ring-2 focus:ring-[#E11D48]/10"
                            >
                                <option v-for="r in receptions" :key="r.id" :value="r.id">
                                    OT {{ r.numero_ot || '#' + r.id }}, {{ dateReception(r.date_reception) }}
                                </option>
                            </select>
                        </div>
                    </div>
                </div>

                <section
                    v-if="documentActuel"
                    id="document"
                    class="scroll-mt-24 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6"
                >
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="flex items-center gap-2 text-base font-black text-[#0B0F19]">
                                <i class="fa-solid fa-file-invoice text-[#E11D48]"></i>
                                {{ documentActuel.type === 'facture' ? 'Facture' : 'Devis' }}
                            </h3>
                            <p class="mt-1 text-xs font-medium text-[#8A8D8F]">
                                {{ documentActuel.numero || 'Numéro non renseigné' }}
                                <template v-if="documentActuel.date"> · {{ dateOuVide(documentActuel.date) }}</template>
                            </p>
                        </div>
                        <span
                            class="rounded-lg px-2.5 py-1 text-xs font-bold ring-1 ring-inset"
                            :class="documentActuel.type === 'facture'
                                ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                : 'bg-amber-50 text-amber-700 ring-amber-200'"
                        >
                            {{ documentActuel.type === 'facture' ? 'Facture prioritaire' : 'Devis proposé' }}
                        </span>
                    </div>

                    <div v-if="documentActuel.lignes.length" class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-[#F8FAFC] text-[#8A8D8F]">
                                <tr>
                                    <th class="px-3 py-2 font-bold">Désignation</th>
                                    <th class="px-3 py-2 text-right font-bold">Qté</th>
                                    <th class="px-3 py-2 text-right font-bold">Montant TTC</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="ligne in documentActuel.lignes" :key="ligne.id">
                                    <td class="px-3 py-2.5 font-medium text-[#0B0F19]">{{ ligne.designation }}</td>
                                    <td class="px-3 py-2.5 text-right text-gray-600">{{ ligne.quantite }}</td>
                                    <td class="px-3 py-2.5 text-right font-bold text-[#0B0F19]">
                                        {{ Number(ligne.montant_ttc || 0).toLocaleString('fr-FR') }} FCFA
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="mt-4 text-xs font-medium text-[#8A8D8F]">Aucune ligne enregistrée.</p>

                    <div class="mt-4 flex justify-end border-t border-gray-100 pt-4">
                        <p class="text-sm font-black text-[#0B0F19]">
                            Total TTC : <span class="text-[#E11D48]">{{ totalDocument.toLocaleString('fr-FR') }} FCFA</span>
                        </p>
                    </div>
                </section>

                <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">

                    <!-- COLONNE GAUCHE ET CENTRE : INFOS PRINCIPALES -->
                    <div class="space-y-6 lg:col-span-2">

                        <section class="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                            <h3 class="flex items-center gap-2 border-b border-gray-100 pb-3 text-base font-black text-[#0B0F19]">
                                <FontAwesomeIcon :icon="faCar" class="text-sm text-[#E11D48]" />
                                Véhicule concerné
                            </h3>
                            <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Immatriculation</dt>
                                    <dd class="mt-0.5 font-mono text-base font-black uppercase text-[#0B0F19]">
                                        {{ vehicule.immatriculation || 'Non renseignée' }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Marque et modèle</dt>
                                    <dd class="mt-0.5 font-bold text-[#0B0F19]">{{ vehicule.marque }} {{ vehicule.modele }}</dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="block text-xs text-[#8A8D8F]">Numéro de châssis (VIN)</dt>
                                    <dd class="mt-0.5 break-all font-mono font-medium text-gray-700">
                                        {{ vehicule.vin || 'Non renseigné' }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Kilométrage à l'entrée</dt>
                                    <dd class="mt-0.5 font-black tabular-nums text-[#E11D48]">
                                        {{ fiche ? kilometrage(fiche.kilometrage) : 'Aucune réception' }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Expiration assurance</dt>
                                    <dd class="mt-0.5 font-medium text-gray-700">
                                        {{ dateOuVide(vehicule.expiration_assurance, 'N/A') }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Expiration SICTA (visite technique)</dt>
                                    <dd class="mt-0.5 font-medium text-gray-700">
                                        {{ dateOuVide(vehicule.expiration_sicta, 'N/A') }}
                                    </dd>
                                </div>
                            </dl>
                        </section>

                        <section class="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                            <h3 class="flex items-center gap-2 border-b border-gray-100 pb-3 text-base font-black text-[#0B0F19]">
                                <FontAwesomeIcon :icon="faUser" class="text-sm text-[#E11D48]" />
                                Client / propriétaire
                            </h3>
                            <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Nom et prénom</dt>
                                    <dd class="mt-0.5 font-bold text-[#0B0F19]">
                                        {{ vehicule.client?.nom }} {{ vehicule.client?.prenom }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Téléphone</dt>
                                    <dd class="mt-0.5 font-bold">
                                        <a
                                            v-if="vehicule.client?.telephone"
                                            :href="`tel:${vehicule.client.telephone}`"
                                            class="text-[#0B0F19] transition hover:text-[#E11D48] focus-visible:outline-none focus-visible:text-[#E11D48]"
                                        >
                                            {{ vehicule.client.telephone }}
                                        </a>
                                        <span v-else class="font-medium text-[#8A8D8F]">Non renseigné</span>
                                    </dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="block text-xs text-[#8A8D8F]">E-mail</dt>
                                    <dd class="mt-0.5 break-all text-gray-700">{{ vehicule.client?.email || 'Aucun e-mail' }}</dd>
                                </div>
                                <div>
                                    <dt class="block text-xs text-[#8A8D8F]">Adresse</dt>
                                    <dd class="mt-0.5 text-gray-700">{{ vehicule.client?.adresse || 'Non renseignée' }}</dd>
                                </div>
                            </dl>
                        </section>

                        <template v-if="fiche">
                            <section class="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                                <h3 class="flex items-center gap-2 border-b border-gray-100 pb-3 text-base font-black text-[#0B0F19]">
                                    <FontAwesomeIcon :icon="faGasPump" class="text-sm text-[#E11D48]" />
                                    Carburant et traitement
                                </h3>
                                <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
                                    <div>
                                        <dt class="block text-xs text-[#8A8D8F]">Niveau de carburant</dt>
                                        <dd class="mt-0.5 font-bold text-[#0B0F19]">{{ fiche.niveau_carburant || 'N/A' }}</dd>
                                    </div>
                                    <div>
                                        <dt class="block text-xs text-[#8A8D8F]">Précision / jauge</dt>
                                        <dd class="mt-0.5 font-medium text-gray-700">{{ fiche.intervalle_niveau_carburant || 'N/A' }}</dd>
                                    </div>
                                    <div>
                                        <dt class="block text-xs text-[#8A8D8F]">Circuit</dt>
                                        <dd class="mt-1">
                                            <span class="inline-block rounded-md bg-gray-100 px-2 py-0.5 text-xs font-bold uppercase text-gray-800">
                                                {{ fiche.circuit || 'N/A' }}
                                            </span>
                                        </dd>
                                    </div>
                                    <div class="sm:col-span-3">
                                        <dt class="block text-xs text-[#8A8D8F]">Personne à contacter</dt>
                                        <dd class="mt-0.5 font-semibold text-[#0B0F19]">
                                            {{ fiche.personne_a_contacter || 'Non renseignée' }}
                                        </dd>
                                    </div>
                                </dl>
                            </section>

                            <section
                                v-if="fiche.remarques_eventuelles"
                                class="space-y-3 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm"
                            >
                                <h3 class="flex items-center gap-2 border-b border-gray-100 pb-3 text-base font-black text-[#0B0F19]">
                                    <FontAwesomeIcon :icon="faNoteSticky" class="text-sm text-[#E11D48]" />
                                    Remarques et observations
                                </h3>
                                <p class="whitespace-pre-line rounded-xl border border-gray-100 bg-[#F8FAFC] p-4 text-sm leading-relaxed text-gray-700">
                                    {{ fiche.remarques_eventuelles }}
                                </p>
                            </section>
                        </template>
                    </div>

                    <!-- COLONNE DROITE : ÉQUIPEMENTS ET PHOTOS -->
                    <div class="space-y-6">

                        <template v-if="fiche">
                            <section class="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                                <h3 class="flex items-center gap-2 border-b border-gray-100 pb-3 text-base font-black text-[#0B0F19]">
                                    <FontAwesomeIcon :icon="faScrewdriverWrench" class="text-sm text-[#E11D48]" />
                                    Équipements et accessoires
                                </h3>
                                <ul class="space-y-1">
                                    <li
                                        v-for="eq in equipmentsList"
                                        :key="eq.key"
                                        class="flex items-center justify-between border-b border-gray-50 py-1.5 text-xs last:border-0"
                                    >
                                        <span class="text-gray-700">{{ eq.label }}</span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 font-bold"
                                            :class="fiche[eq.key] ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-400'"
                                        >
                                            <FontAwesomeIcon :icon="fiche[eq.key] ? faCheck : faXmark" class="text-[10px]" />
                                            {{ fiche[eq.key] ? 'Présent' : 'Absent' }}
                                        </span>
                                    </li>
                                </ul>

                                <div class="flex items-center justify-between border-t border-gray-100 pt-3 text-xs">
                                    <span class="font-semibold text-[#E11D48]">Pare-brise fissuré</span>
                                    <span
                                        class="rounded px-2 py-0.5 font-bold"
                                        :class="fiche.pare_brise_fissure ? 'bg-[#E11D48]/10 text-[#E11D48]' : 'bg-emerald-50 text-emerald-700'"
                                    >
                                        {{ fiche.pare_brise_fissure ? 'OUI (attention)' : 'Non' }}
                                    </span>
                                </div>
                            </section>

                            <section class="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                                <h3 class="flex items-center gap-2 border-b border-gray-100 pb-3 text-base font-black text-[#0B0F19]">
                                    <FontAwesomeIcon :icon="faCamera" class="text-sm text-[#E11D48]" />
                                    Photos d'état initial
                                </h3>
                                <div class="grid grid-cols-2 gap-3 text-xs">
                                    <div v-for="photo in photos" :key="photo.champ" class="space-y-1">
                                        <span class="block text-[10px] font-bold uppercase text-gray-600">{{ photo.label }}</span>
                                        <a
                                            v-if="fiche[photo.champ]"
                                            :href="imageUrl(fiche[photo.champ])"
                                            target="_blank"
                                            rel="noopener"
                                            class="block aspect-video overflow-hidden rounded-lg border border-gray-200 bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#E11D48]/40"
                                        >
                                            <img
                                                :src="imageUrl(fiche[photo.champ])"
                                                :alt="`Photo ${photo.label.toLowerCase()} du véhicule`"
                                                loading="lazy"
                                                class="h-full w-full object-cover transition duration-300 hover:scale-105 motion-reduce:transition-none"
                                            />
                                        </a>
                                        <div
                                            v-else
                                            class="flex aspect-video items-center justify-center rounded-lg border border-dashed border-gray-200 bg-[#F8FAFC] text-[10px] text-gray-400"
                                        >
                                            Non disponible
                                        </div>
                                    </div>
                                </div>

                                <div v-if="photosSupplementaires.length" class="space-y-2 border-t border-gray-100 pt-3">
                                    <span class="block text-[10px] font-bold uppercase text-gray-600">
                                        Photos supplémentaires ({{ photosSupplementaires.length }})
                                    </span>
                                    <div class="grid grid-cols-2 gap-3 text-xs">
                                        <a
                                            v-for="(photo, index) in photosSupplementaires"
                                            :key="photo"
                                            :href="imageUrl(photo)"
                                            target="_blank"
                                            rel="noopener"
                                            class="block aspect-video overflow-hidden rounded-lg border border-gray-200 bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#E11D48]/40"
                                        >
                                            <img
                                                :src="imageUrl(photo)"
                                                :alt="`Photo supplémentaire ${index + 1} du véhicule`"
                                                loading="lazy"
                                                class="h-full w-full object-cover transition duration-300 hover:scale-105 motion-reduce:transition-none"
                                            />
                                        </a>
                                    </div>
                                </div>
                            </section>
                        </template>

                        <section
                            v-else
                            class="rounded-2xl border border-dashed border-gray-300 bg-[#F8FAFC] px-6 py-12 text-center"
                        >
                            <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-white text-[#8A8D8F] ring-1 ring-gray-200">
                                <FontAwesomeIcon :icon="faClipboardList" />
                            </div>
                            <h4 class="text-sm font-extrabold text-[#0B0F19]">Aucune fiche de réception</h4>
                            <p class="mx-auto mt-1 max-w-xs text-xs font-medium leading-relaxed text-[#8A8D8F]">
                                Le carburant, les équipements et les photos apparaîtront ici dès la première réception de ce véhicule à l'atelier.
                            </p>
                        </section>

                    </div>
                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>