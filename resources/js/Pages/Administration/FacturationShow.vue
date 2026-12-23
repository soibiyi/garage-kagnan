<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import axios from 'axios';
import { FAMILLES, FAMILLE_PAR_DEFAUT } from '@/constants/familles.js';

// Taux de TVA réglé par le super administrateur (Système → Paramètres), 18 % par défaut
const TAUX_TVA = (usePage().props.parametres?.tva ?? 18) / 100;
// Taux réellement appliqué à une ligne déjà enregistrée (le taux a pu changer depuis)
const tauxLigne = (ligne) => {
    const ht = Number(ligne.montant_ht);
    return ht > 0 ? Math.round((Number(ligne.montant_ttc) / ht - 1) * 1000) / 10 : Math.round(TAUX_TVA * 1000) / 10;
};

const page = usePage();
const estAdmin = computed(() => page.props.auth?.user?.role === 'admin');

const props = defineProps({
    dossier: Object,
    devisId: { type: Number, default: null },
    demandeModificationEnAttente: { type: Boolean, default: false },
    dateFacture: { type: String, default: null },
    // Modification d'un devis déjà accepté (aucun paiement) : lignes modifiables + cases à cocher
    modeEdition: { type: Boolean, default: false },
    // Facture déjà payée en partie (modification par l'admin) : { encaisse, total_autres_devis }
    facturation: { type: Object, default: null },
});
const petiteFournitureActive = ref(
    props.dossier?.devis?.petite_fourniture_active == null
        ? true
        : !!props.dossier.devis.petite_fourniture_active
);
const petiteFournitureMontantSaisi = ref(props.dossier?.devis?.petite_fourniture_montant ?? '');

// Numéro de facture déduit du numéro d'OT :
//   SGK-02102026/001 (OT)  →  SGK-FAC-02102026/001 (facture)
const numeroFacture = computed(() => {
    const ot = props.dossier?.numero_ot;
    const i = ot ? ot.indexOf('-') : -1;
    if (i > 0) return `${ot.slice(0, i)}-FAC-${ot.slice(i + 1)}`;

    // Dossier sans OT : ancien format
    const d = props.dossier?.devis;
    return d ? `D/1/ADMI/${d.id}/${new Date(d.created_at).getFullYear()}` : '';
});

// Détection automatique de la Famille & Sous-famille selon les mots-clés (comme dans le formulaire de devis)
const detecterFamilleEtSousFamille = (designation) => {
    if (!designation || designation.trim().length === 0) {
        return { famille: FAMILLE_PAR_DEFAUT, sousFamille: '' };
    }

    const texte = designation.toLowerCase();

    for (const [familleNom, sousFamillesList] of Object.entries(FAMILLES)) {
        for (const sousFamille of sousFamillesList) {
            if (texte.includes(sousFamille.toLowerCase()) || texte.includes(familleNom.toLowerCase())) {
                return { famille: familleNom, sousFamille };
            }
        }
    }

    return { famille: FAMILLE_PAR_DEFAUT, sousFamille: '' };
};

// Lignes affichées : copie modifiable en mode édition, lignes du devis sinon
const lignesLocales = ref((props.dossier?.devis?.lignes || []).map((l) => ({ ...l })));
const lignesDevis = computed(() =>
    props.modeEdition ? lignesLocales.value : (props.dossier?.devis?.lignes || [])
);

// Formulaire pour la sélection des lignes acceptées
const form = useForm({
    devis_id: props.devisId ?? props.dossier?.devis?.id,
    lignes_acceptees: props.dossier?.devis?.lignes
        ? props.dossier.devis.lignes.filter(l => l.is_accepted).map(l => l.id)
        : []
});
const demandeModificationForm = useForm({ motif: '' });
const demandeModificationOuverte = ref(false);

const devisComplementVerrouille = computed(() =>
    !estAdmin.value &&
    props.dossier?.devis?.is_complementaire &&
    props.dossier?.devis?.statut === 'accepte' &&
    !!props.dossier?.devis?.a_paiement
);

function envoyerDemandeModification() {
    demandeModificationForm.transform((data) => ({
        ...data,
        devis_id: props.dossier.devis.id,
    })).post(route('administration.devis.complementaire.demande-modification', props.dossier.id), {
        preserveScroll: true,
        onSuccess: () => {
            demandeModificationOuverte.value = false;
            demandeModificationForm.reset();
        },
    });
}

// Organiser et grouper les lignes par famille selon l'ordre prédéfini dans familles.js
const lignesGroupesParFamille = computed(() => {
    if (!lignesDevis.value.length) return [];

    const groupes = {};
    
    lignesDevis.value.forEach(ligne => {
        const familleNom = ligne.famille || FAMILLE_PAR_DEFAUT;
        if (!groupes[familleNom]) {
            groupes[familleNom] = [];
        }
        groupes[familleNom].push(ligne);
    });

    // Ordre d'affichage basé sur les clés de FAMILLES, puis FAMILLE_PAR_DEFAUT à la fin
    const ordreFamilles = [...Object.keys(FAMILLES), FAMILLE_PAR_DEFAUT];

    const resultat = [];
    ordreFamilles.forEach(familleNom => {
        if (groupes[familleNom] && groupes[familleNom].length > 0) {
            resultat.push({
                famille: familleNom,
                lignes: groupes[familleNom]
            });
        }
    });

    // Récupérer les familles non listées s'il y en a
    Object.keys(groupes).forEach(familleNom => {
        if (!ordreFamilles.includes(familleNom) && groupes[familleNom].length > 0) {
            resultat.push({
                famille: familleNom,
                lignes: groupes[familleNom]
            });
        }
    });

    return resultat;
});

// Remise = pourcentage par ligne → montant en F = qté × PU × remise / 100
const montantRemise = (l) => Number(l.quantite || 0) * Number(l.pu_net || 0) * Number(l.remise || 0) / 100;

// Totaux d'un jeu de lignes, avec la petite fourniture définie sur le devis
// (auto = 3 % du TTC, ou montant saisi à la création du devis)
const calculerTotaux = (lignes) => {
    const devis = props.dossier?.devis || {};
    const ht = lignes.reduce((a, l) => a + Number(l.montant_ht || 0), 0);
    const ttcBrut = lignes.reduce((a, l) => a + Number(l.montant_ttc || 0), 0);
    const remises = Math.round(lignes.reduce((a, l) => a + montantRemise(l), 0));
    const actif = props.modeEdition
        ? petiteFournitureActive.value
        : devis.petite_fourniture_active === null || devis.petite_fourniture_active === undefined
            ? true
            : !!devis.petite_fourniture_active;
    const montantSaisi = props.modeEdition
        ? petiteFournitureMontantSaisi.value
        : devis.petite_fourniture_montant;
    const manuel = montantSaisi !== null && montantSaisi !== undefined && montantSaisi !== '';

    let pf = 0;
    if (ttcBrut > 0 && actif) {
        pf = manuel
            ? Math.round(Number(montantSaisi) || 0)
            : Math.round(ttcBrut * 1.03) - Math.round(ttcBrut);
    }

    return { ht, remises, tva: ttcBrut - ht, ttcBrut, pf, manuel, ttc: Math.round(ttcBrut) + pf };
};

const petiteFournitureAuto = computed(() =>
    Math.round(totauxCoches.value.ttcBrut * 1.03) - Math.round(totauxCoches.value.ttcBrut)
);
const petiteFournitureManuelle = computed(() =>
    petiteFournitureMontantSaisi.value !== '' &&
    petiteFournitureMontantSaisi.value !== null &&
    petiteFournitureMontantSaisi.value !== undefined
);
const activerPetiteFournitureSaisie = () => {
    if (petiteFournitureManuelle.value) petiteFournitureActive.value = true;
};

const totauxCoches = computed(() =>
    calculerTotaux(lignesDevis.value.filter(l => form.lignes_acceptees.includes(l.id)))
);
const totauxAcceptes = computed(() =>
    calculerTotaux((props.dossier?.devis?.lignes || []).filter(l => l.is_accepted))
);

// Facture déjà payée en partie : nouveau total de la facture (devis + compléments) vs déjà encaissé
const encaisse = computed(() => Number(props.facturation?.encaisse || 0));
const factureDejaPayee = computed(() => props.modeEdition && encaisse.value > 0);
const nouveauTotalFacture = computed(() => totauxCoches.value.ttc + Number(props.facturation?.total_autres_devis || 0));
const nouveauReste = computed(() => nouveauTotalFacture.value - encaisse.value);
const totalSousEncaisse = computed(() => factureDejaPayee.value && nouveauReste.value < 0);

// --- Mode édition : ajout / suppression de lignes ---
let idTemporaire = 0;
const nouvelleLigne = ref({ designation: '', reference_piece: '', quantite: 1, pu_net: 0, remise: 0, ne_pas_appliquer_tva: false, famille: null, sous_famille: null });
const erreurAjout = ref('');

// Saisie automatique : recherche dans le stock selon la désignation, la marque et le modèle du véhicule
const resultatsPieces = ref([]);
const suggestionsVisibles = ref(false);
const chargementPieces = ref(false);
let minuteurRecherche = null;

const rechercherPiecesStock = async () => {
    const requete = (nouvelleLigne.value.designation || '').trim();
    suggestionsVisibles.value = true;

    if (!requete) {
        resultatsPieces.value = [];
        return;
    }

    chargementPieces.value = true;
    try {
        const response = await axios.get(route('administration.dossiers.rechercher-pieces', props.dossier.id), {
            params: {
                marque: props.dossier.vehicule?.marque || '',
                modele: props.dossier.vehicule?.modele || '',
                q: requete,
            },
        });
        resultatsPieces.value = response.data;
    } catch (error) {
        console.error('Erreur lors de la recherche des pièces :', error);
        resultatsPieces.value = [];
    } finally {
        chargementPieces.value = false;
    }
};

const surSaisieDesignation = () => {
    // Saisie manuelle : on oublie la famille issue d'une pièce choisie précédemment
    nouvelleLigne.value.famille = null;
    nouvelleLigne.value.sous_famille = null;
    clearTimeout(minuteurRecherche);
    minuteurRecherche = setTimeout(rechercherPiecesStock, 250);
};

// Sélection d'une suggestion : pièce du stock, ou famille seule (repli)
const selectionnerPiece = (piece) => {
    const n = nouvelleLigne.value;

    if (piece.source === 'famille') {
        // On garde la désignation saisie, on ne touche ni au prix ni à la référence
        n.famille = piece.famille || null;
        n.sous_famille = piece.sous_famille || null;
    } else {
        n.designation = piece.designation_piece || '';
        n.reference_piece = piece.reference || '';
        n.pu_net = parseFloat(piece.prix_kagnan_ht) || parseFloat(piece.prix_marche_ht) || 0;
        n.famille = piece.famille || null;
        n.sous_famille = piece.sous_famille || null;
    }

    suggestionsVisibles.value = false;
    resultatsPieces.value = [];
};

const fermerSuggestions = () => {
    setTimeout(() => { suggestionsVisibles.value = false; }, 200);
};

const ajouterLigne = () => {
    const n = nouvelleLigne.value;
    const quantite = Number(n.quantite);
    const puNet = Number(n.pu_net);
    const remise = Math.min(Math.max(Number(n.remise) || 0, 0), 100);

    if (!n.designation || !n.designation.trim()) {
        erreurAjout.value = 'La désignation est obligatoire.';
        return;
    }
    if (!(quantite >= 0) || !(puNet >= 0)) {
        erreurAjout.value = 'La quantité et le prix unitaire doivent être des nombres positifs.';
        return;
    }
    erreurAjout.value = '';

    const detection = detecterFamilleEtSousFamille(n.designation);
    const ht = quantite * puNet * (1 - remise / 100);
    const ttc = n.ne_pas_appliquer_tva ? ht : ht * (1 + TAUX_TVA);
    const id = --idTemporaire; // identifiant temporaire (négatif) tant que la ligne n'est pas enregistrée

    lignesLocales.value.push({
        id,
        designation: n.designation.trim(),
        reference_piece: n.reference_piece || '',
        famille: n.famille || detection.famille,
        sous_famille: n.famille ? (n.sous_famille || '') : detection.sousFamille,
        quantite,
        pu_net: puNet,
        remise,
        ne_pas_appliquer_tva: !!n.ne_pas_appliquer_tva,
        montant_ht: ht,
        montant_ttc: ttc,
    });

    // Une ligne ajoutée est acceptée d'office (on peut la décocher ensuite)
    form.lignes_acceptees = [...form.lignes_acceptees, id];

    nouvelleLigne.value = { designation: '', reference_piece: '', quantite: 1, pu_net: 0, remise: 0, ne_pas_appliquer_tva: false, famille: null, sous_famille: null };
    resultatsPieces.value = [];
    suggestionsVisibles.value = false;
};

const supprimerLigne = (ligne) => {
    if (lignesLocales.value.length <= 1) return; // un devis garde au moins une ligne
    lignesLocales.value = lignesLocales.value.filter((l) => l.id !== ligne.id);
    form.lignes_acceptees = form.lignes_acceptees.filter((id) => id !== ligne.id);
};

const submitValidation = () => {
    // Devis déjà accepté : on enregistre les lignes ET les cases cochées en une seule fois
    if (props.modeEdition) {
        const devis = props.dossier.devis;
        const pfActive = petiteFournitureActive.value;
        const pfMontant = petiteFournitureManuelle.value
            ? Math.round(Number(petiteFournitureMontantSaisi.value) || 0)
            : null;

        form.transform(() => ({
            // Devis principal ou complémentaire : on cible toujours le devis affiché
            devis_id: devis.id,
            lignes: lignesLocales.value.map((l) => ({
                quantite: l.quantite,
                designation: l.designation,
                reference_piece: l.reference_piece || null,
                famille: l.famille || null,
                sous_famille: l.sous_famille || null,
                pu_net: l.pu_net,
                remise: l.remise ?? 0,
                ne_pas_appliquer_tva: !!l.ne_pas_appliquer_tva,
                is_accepted: form.lignes_acceptees.includes(l.id),
            })),
            petite_fourniture_active: pfActive,
            petite_fourniture_montant: pfMontant,
        })).put(route('administration.devis.update', props.dossier.id), {
            preserveScroll: true,
        });
        return;
    }

    form.post(route('administration.facturation.valider-devis', props.dossier.id), {
        preserveScroll: true,
    });
};

// Lien de modification d'un devis précis (principal ou complémentaire)
const lienModification = (devis) => devis?.is_complementaire
    ? `${route('administration.devis.edit', props.dossier.id)}?devis_id=${devis.id}`
    : route('administration.devis.edit', props.dossier.id);

// Un devis complémentaire accepté reste modifiable tant qu'il n'a pas reçu de paiement.
const peutModifier = (devis) => !!devis && (
    estAdmin.value ||
    devis.statut === 'en_attente' ||
    (devis.statut === 'accepte' && !devis.a_paiement)
);

// Un seul devis complémentaire par dossier
const aDejaUnComplement = computed(() =>
    !!props.dossier?.devis?.is_complementaire || (props.dossier?.devis_complements?.length ?? 0) > 0
);

// Suppression totale d'un devis (admin) : le devis principal emporte ses devis complémentaires
const supprimerDevis = (devis) => {
    if (!devis) return;
    const message = devis.is_complementaire
        ? `Supprimer définitivement le devis complémentaire #${devis.id} ?\n\nLa facture sera recalculée.`
        : `Supprimer définitivement le devis #${devis.id}${props.dossier?.devis_complements?.length ? ' ET ses devis complémentaires' : ''} ?\n\nLe dossier reviendra à l'atelier (ou sera annulé s'il s'agit d'un devis direct).`;
    if (!window.confirm(message)) return;

    router.delete(route('administration.devis.destroy', { dossier: props.dossier.id, devis: devis.id }), {
        preserveScroll: true,
    });
};

const formatDate = (dateString) => {
    if (!dateString) return '';
    return new Date(dateString).toLocaleDateString('fr-FR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric'
    });
};

const imprimer = () => {
    window.print();
};

const retour = () => {
    if (window.history.length > 1) {
        window.history.back();
    } else {
        router.visit(route('administration.facturation.index'));
    }
};
</script>

<template>
    <Head :title="`Devis / Facture - Dossier #${dossier.numero_ot || dossier.id}`" />

    <AuthenticatedLayout>
        <!-- En-tête de page (masqué à l'impression) -->
        <template #header>
            <div class="flex justify-between items-center print:hidden">
                <div class="flex items-center gap-2">
                    <h2 class="text-xl font-bold tracking-tight text-gray-900 flex items-center gap-2">
                        <i class="fa-solid fa-file-invoice text-[#E11D48]"></i>
                        <span>{{ modeEdition ? (dossier.devis?.is_complementaire ? 'Modification du devis complémentaire' : 'Modification du Devis') : (dossier.devis?.is_complementaire ? 'Validation du devis complémentaire' : 'Validation Devis / Facturation') }} - OT : {{ dossier.numero_ot || dossier.id }}</span>
                    </h2>
                </div>
                <div class="flex items-center space-x-3">
                    <Link
                        v-if="!modeEdition && dossier.devis?.is_complementaire && peutModifier(dossier.devis)"
                        :href="lienModification(dossier.devis)"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold uppercase tracking-wider text-gray-700 shadow-sm transition hover:bg-gray-50"
                    >
                        <i class="fa-solid fa-pen text-[11px]"></i>
                        <span>Modifier</span>
                    </Link>
                    <button
                        v-if="!modeEdition && estAdmin && dossier.devis"
                        type="button"
                        @click="supprimerDevis(dossier.devis)"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-red-300 bg-red-50 px-4 py-2 text-xs font-bold uppercase tracking-wider text-red-700 shadow-sm transition hover:bg-red-100"
                        title="Suppression définitive (réservée à l'administrateur)"
                    >
                        <i class="fa-solid fa-trash text-[11px]"></i>
                        <span>Supprimer le devis</span>
                    </button>
                    <Link
                        v-if="!modeEdition && dossier.devis && !aDejaUnComplement"
                        :href="route('administration.devis.complementaire.create', dossier.id)"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-amber-500 px-4 py-2 text-xs font-bold uppercase tracking-wider text-white shadow-sm transition hover:bg-amber-600"
                    >
                        <i class="fa-solid fa-plus text-[11px]"></i>
                        <span>Devis complémentaire</span>
                    </Link>
                    <button 
                        @click="imprimer" 
                        class="inline-flex items-center gap-1.5 px-4 py-2 bg-gray-800 hover:bg-gray-900 text-white font-bold uppercase tracking-wider rounded-lg shadow-sm transition text-xs"
                    >
                        <i class="fa-solid fa-print text-[11px]"></i>
                        <span>Imprimer</span>
                    </button>
                    <button 
                        type="button"
                        @click="retour"
                        class="inline-flex items-center gap-1 text-xs text-gray-600 hover:text-gray-900 font-medium"
                    >
                        <i class="fa-solid fa-arrow-left text-[10px]"></i>
                        <span>Retour</span>
                    </button>
                </div>
            </div>
        </template>

        <div class="py-8 bg-white min-h-screen text-gray-900 print:py-0 print:bg-white">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 print:max-w-none print:px-0 print:mx-0">
                
                <div v-if="!dossier.devis" class="bg-white shadow-xl shadow-gray-200/50 rounded-2xl p-12 border border-gray-100 text-center print:hidden">
                    <div class="w-12 h-12 rounded-full bg-gray-50 border border-gray-200 flex items-center justify-center text-gray-400 mx-auto mb-3">
                        <i class="fa-solid fa-triangle-exclamation text-xl"></i>
                    </div>
                    <h3 class="text-sm font-bold text-gray-900 uppercase tracking-wider">Aucun devis disponible</h3>
                    <p class="text-xs text-gray-500 mt-1">Aucun devis n'a encore été généré pour ce dossier.</p>
                </div>

                <div v-else>
                    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                        <span class="rounded-md bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-700">
                            Devis #{{ dossier.devis.id }}
                        </span>
                        <span v-if="dossier.devis.is_complementaire" class="rounded-md bg-amber-100 px-3 py-1.5 text-xs font-bold text-amber-800">
                            Complémentaire · OT {{ dossier.numero_ot || dossier.id }}
                        </span>
                        <Link
                            v-if="dossier.devis.is_complementaire && dossier.devis_initial_id"
                            :href="`${route('administration.facturation.show', dossier.id)}?devis_id=${dossier.devis_initial_id}`"
                            class="text-xs font-semibold text-[#E11D48] underline"
                        >
                            Voir le devis initial
                        </Link>
                    </div>
                    <div v-if="dossier.devis_complements?.length" class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 print:hidden">
                        <h3 class="mb-2 text-xs font-bold uppercase tracking-wide text-amber-900">Devis complémentaires</h3>
                        <div v-for="devisComplement in dossier.devis_complements" :key="devisComplement.id" class="flex flex-wrap items-center justify-between gap-2 border-t border-amber-200 py-2 text-xs">
                            <span class="font-semibold text-amber-950">Devis #{{ devisComplement.id }} · {{ new Date(devisComplement.created_at).toLocaleDateString('fr-FR') }}</span>
                            <span class="flex items-center gap-3">
                                <span class="capitalize text-amber-800">{{ devisComplement.statut?.replace('_', ' ') }}</span>
                                <Link
                                    :href="`${route('administration.facturation.show', dossier.id)}?devis_id=${devisComplement.id}`"
                                    class="font-semibold text-[#E11D48] underline"
                                >
                                    Consulter
                                </Link>
                                <Link
                                    v-if="peutModifier(devisComplement)"
                                    :href="lienModification(devisComplement)"
                                    class="font-semibold text-gray-700 underline"
                                >
                                    Modifier
                                </Link>
                                <button
                                    v-if="estAdmin"
                                    type="button"
                                    @click="supprimerDevis(devisComplement)"
                                    class="font-semibold text-red-700 underline"
                                >
                                    Supprimer
                                </button>
                            </span>
                        </div>
                    </div>

                    <section v-if="devisComplementVerrouille" class="mb-5 rounded-xl border border-rose-200 bg-rose-50 p-4 print:hidden">
                        <p v-if="demandeModificationEnAttente" class="text-sm font-semibold text-rose-900">
                            Une demande de modification de ce devis est déjà en attente auprès de l’administrateur.
                        </p>
                        <template v-else>
                            <button
                                v-if="!demandeModificationOuverte"
                                type="button"
                                class="inline-flex items-center gap-2 rounded-lg bg-[#E11D48] px-4 py-2 text-xs font-bold text-white hover:bg-rose-700"
                                @click="demandeModificationOuverte = true"
                            >
                                <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                                Demande de modification
                            </button>
                            <form v-else class="space-y-3" @submit.prevent="envoyerDemandeModification">
                                <label for="motif-demande-modification" class="block text-sm font-bold text-rose-950">
                                    Justification de la demande
                                </label>
                                <p class="text-xs text-rose-800">
                                    L’administrateur examinera la demande et réalisera lui-même la modification. Votre justification restera dans l’historique.
                                </p>
                                <textarea
                                    id="motif-demande-modification"
                                    v-model="demandeModificationForm.motif"
                                    rows="3"
                                    maxlength="2000"
                                    minlength="5"
                                    required
                                    class="w-full rounded-lg border border-rose-200 bg-white p-3 text-sm focus:border-rose-500 focus:ring-rose-500"
                                    placeholder="Expliquez pourquoi ce devis complémentaire doit être modifié."
                                ></textarea>
                                <p v-if="demandeModificationForm.errors.motif" class="text-xs font-semibold text-red-700">
                                    {{ demandeModificationForm.errors.motif }}
                                </p>
                                <div class="flex flex-wrap justify-end gap-2">
                                    <button
                                        type="button"
                                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700"
                                        :disabled="demandeModificationForm.processing"
                                        @click="demandeModificationOuverte = false"
                                    >
                                        Annuler
                                    </button>
                                    <button
                                        type="submit"
                                        class="rounded-lg bg-[#E11D48] px-4 py-2 text-xs font-bold text-white disabled:opacity-50"
                                        :disabled="demandeModificationForm.processing"
                                    >
                                        <i v-if="demandeModificationForm.processing" class="fa-solid fa-spinner fa-spin mr-1" aria-hidden="true"></i>
                                        Envoyer à l’administrateur
                                    </button>
                                </div>
                            </form>
                        </template>
                    </section>

                    <!-- MODE 1 : DEVIS EN ATTENTE (Saisie du choix client) -->
                    <form v-if="dossier.devis.statut === 'en_attente' || modeEdition" @submit.prevent="submitValidation">
                        <div class="invoice-sheet bg-white shadow-2xl shadow-gray-200/50 sm:rounded-2xl p-8 border border-gray-100 print:shadow-none print:border-none print:p-2 text-gray-800">
                            
                            <!-- En-tête -->
                            <div class="flex justify-between items-start border-b-2 border-gray-900 pb-3 mb-3">
                                <div>
                                    <span class="kg-logo-noel"><img src="/images/logo-kagnan.png" alt="Garage Kagnan" class="h-16 w-auto object-contain" /></span>
                                    <p class="text-xs font-medium text-gray-500 mt-0.5">Service Entretien & Réparation Automobile</p>
                                </div>
                                <div class="border-2 border-gray-900 p-2 text-right rounded-xl min-w-[220px] bg-gray-50/50">
                                    <p class="text-xs font-bold uppercase bg-gray-200/80 px-2 py-0.5 mb-1 text-center rounded text-gray-900 tracking-wider">Devis / Facture Provisoire</p>
                                    <p class="text-xs text-gray-700 mb-0.5"><span class="font-semibold text-gray-900">N° :</span> {{ numeroFacture }}</p>
                                    <p class="text-xs text-gray-700 mb-0.5"><span class="font-semibold text-gray-900">Date :</span> {{ formatDate(dateFacture || dossier.devis.created_at) }}</p>
                                    <p class="text-xs text-gray-700"><span class="font-semibold text-gray-900">Statut :</span> <span class="capitalize font-semibold text-[#E11D48]">{{ dossier.devis.statut?.replace('_', ' ') }}</span></p>
                                </div>
                            </div>

                            <!-- Infos Client & Véhicule -->
                            <div class="grid grid-cols-2 gap-4 border border-gray-900 text-xs mb-3 rounded-lg overflow-hidden">
                                <div class="p-2.5 border-r border-gray-900 space-y-1">
                                    <p class="font-bold underline uppercase bg-gray-100 p-1 mb-1 text-gray-900 tracking-wider flex items-center gap-1.5">
                                        <i class="fa-solid fa-user text-gray-500 text-[11px]"></i>
                                        <span>Client</span>
                                    </p>
                                    <p><span class="font-semibold">Nom client :</span> {{ dossier.vehicule?.client?.nom }} {{ dossier.vehicule?.client?.prenom }}</p>
                                    <p><span class="font-semibold">Adresse :</span> {{ dossier.vehicule?.client?.adresse || 'N/A' }}</p>
                                    <p><span class="font-semibold">Téléphone :</span> {{ dossier.vehicule?.client?.telephone || 'N/A' }}</p>
                                    <p><span class="font-semibold">Code Equipe :</span> {{ dossier.mecanicien_id || 'N/A' }}</p>
                                </div>
                                <div class="p-2.5 space-y-1">
                                    <p class="font-bold underline uppercase bg-gray-100 p-1 mb-1 text-gray-900 tracking-wider flex items-center gap-1.5">
                                        <i class="fa-solid fa-circle-info text-gray-500 text-[11px]"></i>
                                        <span>Divers</span>
                                    </p>
                                    <p><span class="font-semibold">N° OT :</span> {{ dossier.numero_ot || dossier.id }}</p>
                                    <p><span class="font-semibold">Immatriculation :</span> {{ dossier.vehicule?.immatriculation }}</p>
                                    <p><span class="font-semibold">Marque :</span> {{ dossier.vehicule?.marque }}</p>
                                    <p><span class="font-semibold">Type :</span> {{ dossier.vehicule?.modele }}</p>
                                    <p><span class="font-semibold">Kilométrages :</span> {{ dossier.kilometrage || 'N/A' }}</p>
                                </div>
                            </div>
                            
                            <div class="border-x border-b border-gray-900 px-3 py-1 text-xs mb-3 -mt-3 rounded-b-lg bg-gray-50/30">
                                <span class="font-semibold">N° Chassis :</span> <span class="font-mono">{{ dossier.vehicule?.vin || 'N/A' }}</span>
                            </div>

                            <!-- Tableau REGROUPÉ PAR FAMILLE -->
                            <div class="mb-3">
                                <div class="bg-gray-900 text-white px-3 py-1 rounded-t-lg">
                                    <p class="text-xs font-bold uppercase tracking-wider flex items-center gap-2">
                                        <i class="fa-solid fa-list-check text-gray-400 text-[11px]"></i>
                                        <span>Prestations & Pièces proposées par famille</span>
                                    </p>
                                </div>

                                <table class="min-w-full border-collapse border border-gray-900 text-xs">
                                    <thead>
                                        <tr class="bg-gray-100 border-b border-gray-900 text-center font-semibold">
                                            <th class="border-r border-gray-900 p-1 w-10 print:hidden">Acc.</th>
                                            <th class="border-r border-gray-900 p-1 w-16">Quantité</th>
                                            <th class="border-r border-gray-900 p-1 text-left">Désignation / Réf</th>
                                            <th class="border-r border-gray-900 p-1 w-20">PU Net</th>
                                            <th class="border-r border-gray-900 p-1 w-16">Remise</th>
                                            <th class="border-r border-gray-900 p-1 w-20">TVA</th>
                                            <th class="p-1 w-24">Montant HT</th>
                                            <th v-if="modeEdition" class="border-l border-gray-900 p-1 w-10 print:hidden">Suppr.</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template v-for="groupe in lignesGroupesParFamille" :key="groupe.famille">
                                            <!-- EN-TÊTE DE LA FAMILLE -->
                                            <tr class="bg-gray-200/80 border-y border-gray-900 font-bold">
                                                <td :colspan="modeEdition ? 8 : 7" class="px-3 py-1 text-gray-900 uppercase tracking-wider text-[11px]">
                                                    <i class="fa-solid fa-layer-group text-slate-600 mr-1.5"></i>
                                                    <span>{{ groupe.famille }}</span>
                                                </td>
                                            </tr>

                                            <!-- LIGNES DE LA FAMILLE -->
                                            <tr v-for="ligne in groupe.lignes" :key="ligne.id" :class="{'bg-gray-50 opacity-60 print:opacity-100': !form.lignes_acceptees.includes(ligne.id)}" class="border-b border-gray-300 text-center hover:bg-gray-50/50">
                                                <td class="border-r border-gray-900 p-1 print:hidden">
                                                    <input 
                                                        type="checkbox" 
                                                        :value="ligne.id" 
                                                        v-model="form.lignes_acceptees"
                                                        class="rounded border-gray-300 text-[#E11D48] focus:ring-[#E11D48]"
                                                    />
                                                </td>
                                                <td class="border-r border-gray-900 p-1 font-medium">{{ ligne.quantite }}</td>
                                                <td class="border-r border-gray-900 p-1 text-left">
                                                    <span class="font-medium text-gray-900">{{ ligne.designation }}</span>
                                                    <span v-if="ligne.sous_famille" class="text-[10px] text-gray-500 font-semibold ml-1">({{ ligne.sous_famille }})</span>
                                                    <span v-if="ligne.reference_piece" class="block text-[10px] text-gray-500 font-mono">Réf : {{ ligne.reference_piece }}</span>
                                                    <span v-if="!form.lignes_acceptees.includes(ligne.id)" class="hidden print:inline-block text-[10px] italic text-red-600 ml-1">(Refusé par le client)</span>
                                                </td>
                                                <td class="border-r border-gray-900 p-1 text-right">{{ Number(ligne.pu_net).toLocaleString() }} F</td>
                                                <td class="border-r border-gray-900 p-1 text-right">{{ Number(ligne.remise || 0) }} %</td>
                                                <td class="border-r border-gray-900 p-1 text-center">
                                                    <span v-if="ligne.ne_pas_appliquer_tva" class="text-amber-600 font-semibold bg-amber-50 px-1 py-0.5 rounded border border-amber-200 text-[10px]">Exonéré</span>
                                                    <span v-else class="text-gray-600">{{ tauxLigne(ligne) }}%</span>
                                                </td>
                                                <td class="p-1 text-right font-bold text-gray-900">{{ Number(ligne.montant_ht).toLocaleString() }} F</td>
                                                <td v-if="modeEdition" class="border-l border-gray-900 p-1 print:hidden">
                                                    <button
                                                        type="button"
                                                        @click="supprimerLigne(ligne)"
                                                        :disabled="lignesLocales.length <= 1"
                                                        class="w-6 h-6 bg-rose-50 hover:bg-rose-500 text-rose-500 hover:text-white rounded flex items-center justify-center mx-auto border border-rose-200 transition disabled:opacity-40 disabled:cursor-not-allowed"
                                                        title="Supprimer la ligne"
                                                    >
                                                        <i class="fa-solid fa-trash-can text-[10px]"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Ajout d'une ligne (modification d'un devis accepté) -->
                            <div v-if="modeEdition" class="mb-3 print:hidden border border-dashed border-gray-300 rounded-lg p-3 bg-white">
                                <p class="text-xs font-bold uppercase tracking-wider text-gray-700 mb-2 flex items-center gap-2">
                                    <i class="fa-solid fa-plus text-[#E11D48] text-[11px]"></i>
                                    <span>Ajouter une ligne</span>
                                </p>
                                <div class="grid grid-cols-2 md:grid-cols-12 gap-2 text-xs">
                                    <div class="col-span-2 md:col-span-5 relative">
                                        <label class="block text-[10px] font-semibold text-gray-500 mb-0.5">Désignation * <span class="font-normal text-gray-400">(recherche dans le stock)</span></label>
                                        <input
                                            type="text"
                                            v-model="nouvelleLigne.designation"
                                            @input="surSaisieDesignation"
                                            @focus="rechercherPiecesStock"
                                            @blur="fermerSuggestions"
                                            @keydown.enter.prevent="ajouterLigne"
                                            placeholder="Ex: Plaquettes de frein"
                                            autocomplete="off"
                                            class="w-full rounded-lg border-gray-300 text-xs uppercase p-2 focus:border-[#E11D48] focus:ring-[#E11D48]"
                                        />

                                        <!-- Suggestions : pièces du stock (prix selon le véhicule) ou famille seule -->
                                        <div v-if="suggestionsVisibles && resultatsPieces.length > 0" class="absolute left-0 right-0 z-[999] mt-1 bg-white border border-gray-200 rounded-lg shadow-2xl max-h-48 overflow-y-auto">
                                            <div
                                                v-for="piece in resultatsPieces"
                                                :key="piece.id"
                                                @mousedown.prevent="selectionnerPiece(piece)"
                                                class="px-3 py-2 hover:bg-gray-100 cursor-pointer text-xs border-b border-gray-100 last:border-none flex justify-between items-center gap-3"
                                            >
                                                <!-- Pièce du stock -->
                                                <template v-if="piece.source !== 'famille'">
                                                    <div>
                                                        <span class="font-bold text-gray-800 uppercase">{{ piece.designation_piece }}</span>
                                                        <span v-if="piece.reference" class="text-[10px] text-gray-400 block">Réf: {{ piece.reference }}</span>
                                                    </div>
                                                    <span class="font-mono text-[#E11D48] font-semibold whitespace-nowrap">{{ piece.prix_kagnan_ht || piece.prix_marche_ht || 0 }} F</span>
                                                </template>

                                                <!-- Repli : famille / sous-famille seulement -->
                                                <template v-else>
                                                    <div>
                                                        <span class="font-bold text-gray-700 flex items-center gap-1.5">
                                                            <i class="fa-solid fa-layer-group text-gray-400 text-[10px]"></i>
                                                            <span>{{ piece.famille }}</span>
                                                        </span>
                                                        <span v-if="piece.sous_famille" class="text-[10px] text-gray-500 block">{{ piece.sous_famille }}</span>
                                                    </div>
                                                    <span class="text-[10px] text-gray-400 whitespace-nowrap">Famille uniquement</span>
                                                </template>
                                            </div>
                                        </div>
                                        <p v-else-if="suggestionsVisibles && chargementPieces" class="absolute left-0 mt-1 text-[10px] text-gray-400">Recherche...</p>
                                    </div>
                                    <div class="col-span-2 md:col-span-3">
                                        <label class="block text-[10px] font-semibold text-gray-500 mb-0.5">Réf. pièce</label>
                                        <input type="text" v-model="nouvelleLigne.reference_piece" @keydown.enter.prevent="ajouterLigne" class="w-full rounded-lg border-gray-300 text-xs p-2 focus:border-[#E11D48] focus:ring-[#E11D48]" />
                                    </div>
                                    <div class="md:col-span-2">
                                        <label class="block text-[10px] font-semibold text-gray-500 mb-0.5">Quantité</label>
                                        <input type="number" min="0" step="any" v-model="nouvelleLigne.quantite" @keydown.enter.prevent="ajouterLigne" class="w-full rounded-lg border-gray-300 text-xs p-2 focus:border-[#E11D48] focus:ring-[#E11D48]" />
                                    </div>
                                    <div class="md:col-span-2">
                                        <label class="block text-[10px] font-semibold text-gray-500 mb-0.5">PU Net</label>
                                        <input type="number" min="0" step="any" v-model="nouvelleLigne.pu_net" @keydown.enter.prevent="ajouterLigne" class="w-full rounded-lg border-gray-300 text-xs p-2 focus:border-[#E11D48] focus:ring-[#E11D48]" />
                                    </div>
                                    <div class="md:col-span-2">
                                        <label class="block text-[10px] font-semibold text-gray-500 mb-0.5">Remise (%)</label>
                                        <input type="number" min="0" max="100" step="any" v-model="nouvelleLigne.remise" @keydown.enter.prevent="ajouterLigne" class="w-full rounded-lg border-gray-300 text-xs p-2 focus:border-[#E11D48] focus:ring-[#E11D48]" />
                                    </div>
                                    <label class="col-span-2 md:col-span-3 flex items-end gap-1.5 pb-2 text-gray-600 font-medium">
                                        <input type="checkbox" v-model="nouvelleLigne.ne_pas_appliquer_tva" class="rounded border-gray-300 text-[#E11D48] focus:ring-[#E11D48]" />
                                        <span>Exonéré de TVA</span>
                                    </label>
                                    <div class="col-span-2 md:col-span-2 flex items-end">
                                        <button type="button" @click="ajouterLigne" class="w-full px-3 py-2 bg-gray-800 hover:bg-gray-900 text-white font-bold uppercase tracking-wider rounded-lg transition text-[11px]">
                                            Ajouter
                                        </button>
                                    </div>
                                </div>
                                <p v-if="erreurAjout" class="mt-2 text-[11px] font-bold text-[#E11D48]">{{ erreurAjout }}</p>
                            </div>

                            <!-- Actions -->
                            <div class="mb-4 flex justify-between items-center print:hidden bg-gray-50 p-3 rounded-lg border border-gray-200">
                                <span class="text-xs text-gray-600 font-medium">
                                    {{ modeEdition
                                        ? 'Ajoutez ou supprimez des lignes, cochez celles acceptées par le client puis enregistrez : tout est enregistré en une seule fois.'
                                        : 'Cochez les lignes acceptées par le client puis enregistrez pour valider la facture définitive.' }}
                                </span>
                                <button
                                    type="submit"
                                    :disabled="form.processing || totalSousEncaisse"
                                    class="px-4 py-2 bg-[#E11D48] hover:bg-rose-700 text-white font-bold uppercase tracking-wider rounded-lg shadow transition text-xs disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {{ modeEdition ? 'Enregistrer les modifications' : 'Enregistrer le choix du client' }}
                                </button>
                            </div>

                            <!-- Facture déjà payée en partie : modification réservée à l'admin -->
                            <div
                                v-if="factureDejaPayee"
                                class="mb-4 print:hidden rounded-lg border p-3 text-xs"
                                :class="totalSousEncaisse ? 'border-rose-300 bg-rose-50 text-[#BE123C]' : 'border-amber-300 bg-amber-50 text-amber-900'"
                            >
                                <p class="flex items-center gap-2 font-black uppercase tracking-wider">
                                    <i class="fa-solid fa-user-shield" aria-hidden="true"></i>
                                    Facture déjà payée en partie — modification administrateur
                                </p>
                                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    <p>Déjà encaissé : <b class="tabular-nums">{{ encaisse.toLocaleString() }} F</b></p>
                                    <p>Nouveau total facture : <b class="tabular-nums">{{ nouveauTotalFacture.toLocaleString() }} F</b></p>
                                    <p>
                                        Nouveau reste à payer :
                                        <b class="tabular-nums">{{ Math.max(nouveauReste, 0).toLocaleString() }} F</b>
                                        <span v-if="nouveauReste === 0" class="ml-1 font-bold text-emerald-700">(soldée)</span>
                                    </p>
                                </div>
                                <p v-if="totalSousEncaisse" class="mt-2 font-bold">
                                    Le nouveau total est inférieur à ce qui a déjà été encaissé : gardez au moins {{ encaisse.toLocaleString() }} F de lignes acceptées.
                                </p>
                                <p v-else class="mt-2">
                                    Les versements déjà enregistrés sont conservés ; le statut de la facture (payée / partiellement payée) est recalculé à l'enregistrement.
                                </p>
                            </div>

                            <div v-if="Object.keys(form.errors).length" class="mb-4 print:hidden bg-rose-50 border border-rose-200 text-[#E11D48] text-xs font-bold rounded-lg p-3">
                                {{ Object.values(form.errors)[0] }}
                            </div>

                            <!-- Totaux -->
                            <div class="flex justify-end mb-3" v-if="lignesDevis.length > 0">
                                <div class="w-72 border border-gray-900 text-xs rounded-lg overflow-hidden shadow-sm">
                                    <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-gray-50">
                                        <span class="font-semibold text-gray-700">Total HT (Accepté)</span>
                                        <span class="font-medium">
                                            {{ lignesDevis.filter(l => form.lignes_acceptees.includes(l.id)).reduce((acc, l) => acc + Number(l.montant_ht), 0).toLocaleString() }} F
                                        </span>
                                    </div>
                                    <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-white">
                                        <span class="font-semibold text-gray-700">Total Remises</span>
                                        <span class="font-medium">
                                            {{ totauxCoches.remises.toLocaleString() }} F
                                        </span>
                                    </div>
                                    <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-white">
                                        <span class="font-semibold text-gray-700">TVA Totale</span>
                                        <span class="font-medium">
                                            {{ lignesDevis.filter(l => form.lignes_acceptees.includes(l.id)).reduce((acc, l) => acc + (Number(l.montant_ttc) - Number(l.montant_ht)), 0).toLocaleString() }} F
                                        </span>
                                    </div>
                                    <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-gray-50">
                                        <span class="font-semibold text-gray-700">Petite fourniture <span v-if="totauxCoches.manuel" class="text-[10px] font-normal text-gray-500">(saisie)</span><span v-else class="text-[10px] font-normal text-gray-500">(3 %)</span></span>
                                        <span class="font-medium">{{ totauxCoches.pf.toLocaleString() }} F</span>
                                    </div>
                                    <div class="flex justify-between px-3 py-1.5 font-black bg-gray-200 text-sm text-gray-900">
                                        <span>Total TTC à Payer</span>
                                        <span class="text-[#E11D48]">
                                            {{ totauxCoches.ttc.toLocaleString() }} F
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div
                                v-if="modeEdition && estAdmin"
                                class="mb-3 flex flex-wrap items-end justify-end gap-x-3 gap-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs print:hidden"
                            >
                                <label
                                    class="flex items-center gap-1.5 font-semibold text-gray-700"
                                    :class="petiteFournitureManuelle ? 'cursor-not-allowed opacity-80' : 'cursor-pointer'"
                                >
                                    <input
                                        v-model="petiteFournitureActive"
                                        type="checkbox"
                                        :disabled="petiteFournitureManuelle"
                                        class="rounded border-gray-300 text-[#E11D48] focus:ring-[#E11D48]"
                                    />
                                    Petite fourniture
                                </label>
                                <label class="text-[10px] font-semibold text-gray-600">
                                    Montant manuel (F)
                                    <input
                                        v-model="petiteFournitureMontantSaisi"
                                        type="number"
                                        min="0"
                                        step="1"
                                        :disabled="!petiteFournitureActive"
                                        :placeholder="`Automatique 3 % : ${petiteFournitureAuto.toLocaleString()}`"
                                        class="mt-1 block w-48 rounded-lg border-gray-300 text-right text-xs text-gray-900 focus:border-[#E11D48] focus:ring-[#E11D48] disabled:bg-gray-100"
                                        @input="activerPetiteFournitureSaisie"
                                    />
                                </label>
                                <span class="font-bold text-gray-700">
                                    Appliquée : {{ totauxCoches.pf.toLocaleString() }} F
                                </span>
                                <p class="basis-full text-right text-[10px] text-gray-500">
                                    Vide = calcul automatique à 3 %. Saisir 0 désactive le supplément.
                                </p>
                            </div>

                            <!-- Conditions -->
                            <div class="border border-gray-900 p-2 text-xs mb-3 rounded-lg bg-rose-50/30 border-rose-200">
                                <p class="font-bold underline text-[#E11D48] mb-0.5 uppercase tracking-wider">NB :</p>
                                <p class="font-bold text-gray-900 tracking-wide">PAYER UNE AVANCE DE 70% AVANT TRAVAUX</p>
                            </div>

                            <!-- Mises en garde -->
                            <div class="text-[10px] leading-snug text-gray-700 mb-3 space-y-1">
                                <p><span class="font-bold text-[#E11D48]">(*)</span> Ce devis est valable <span class="font-semibold">15 jours</span> à compter de sa réception. Passé ce délai sans réaction de votre part, il ne sera plus valable et les prix des pièces pourront être révisés.</p>
                                <p><span class="font-bold text-[#E11D48]">(**)</span> Si, <span class="font-semibold">3 jours</span> après la réception de ce devis, nous n'avons reçu aucune réponse de votre part et que votre véhicule se trouve toujours dans notre garage sous notre responsabilité, des frais de gardiennage de <span class="font-semibold">3 000 F CFA par jour</span> vous seront facturés.</p>
                            </div>

                            <!-- Pied de page légal -->
                            <div class="mt-2 pt-2 border-t border-gray-300 text-[9px] text-center text-gray-500 space-y-0.5">
                                <p>Siège : Yopougon Zone Industrielle & Terminus 27 NCC : 1113876 J - RCCM : CI- ABJ-2012-B-5126</p>
                                <p>Régime d'imposition : Taxe d'Etat de l'Entreprenant (TEE)</p>
                                <p>Tel : 25 23 01 90 86 / 07 08 38 83 25/ 05 44 10 00 78 E-mail : garagekagnan@gmail.com</p>
                            </div>

                        </div>
                    </form>

                    <!-- MODE 2 : DEVIS DÉJÀ VALIDÉ -->
                    <div v-else class="invoice-sheet bg-white shadow-2xl shadow-gray-200/50 sm:rounded-2xl p-8 border border-gray-100 print:shadow-none print:border-none print:p-2 text-gray-800">
                        
                        <!-- En-tête -->
                        <div class="flex justify-between items-start border-b-2 border-gray-900 pb-3 mb-3">
                            <div>
                                <span class="kg-logo-noel"><img src="/images/logo-kagnan.png" alt="Garage Kagnan" class="h-16 w-auto object-contain" /></span>
                                <p class="text-xs font-medium text-gray-500 mt-0.5">Service Entretien & Réparation Automobile</p>
                            </div>
                            <div class="border-2 border-gray-900 p-2 text-right rounded-xl min-w-[220px] bg-gray-50/50">
                                <p class="text-xs font-bold uppercase bg-emerald-100 px-2 py-0.5 mb-1 text-center rounded text-emerald-800 tracking-wider">Devis Validé</p>
                                <p class="text-xs text-gray-700 mb-0.5"><span class="font-semibold text-gray-900">N° :</span> {{ numeroFacture }}</p>
                                <p class="text-xs text-gray-700 mb-0.5"><span class="font-semibold text-gray-900">Date :</span> {{ formatDate(dateFacture || dossier.devis.created_at) }}</p>
                                <p class="text-xs text-gray-700"><span class="font-semibold text-gray-900">Statut :</span> <span class="capitalize font-semibold text-emerald-600">Accepté</span></p>
                            </div>
                        </div>

                        <!-- Infos Client & Véhicule -->
                        <div class="grid grid-cols-2 gap-4 border border-gray-900 text-xs mb-3 rounded-lg overflow-hidden">
                            <div class="p-2.5 border-r border-gray-900 space-y-1">
                                <p class="font-bold underline uppercase bg-gray-100 p-1 mb-1 text-gray-900 tracking-wider flex items-center gap-1.5">
                                    <i class="fa-solid fa-user text-gray-500 text-[11px]"></i>
                                    <span>Client</span>
                                </p>
                                <p><span class="font-semibold">Nom client :</span> {{ dossier.vehicule?.client?.nom }} {{ dossier.vehicule?.client?.prenom }}</p>
                                <p><span class="font-semibold">Adresse :</span> {{ dossier.vehicule?.client?.adresse || 'N/A' }}</p>
                                <p><span class="font-semibold">Téléphone :</span> {{ dossier.vehicule?.client?.telephone || 'N/A' }}</p>
                                <p><span class="font-semibold">Code Equipe :</span> {{ dossier.mecanicien_id || 'N/A' }}</p>
                            </div>
                            <div class="p-2.5 space-y-1">
                                <p class="font-bold underline uppercase bg-gray-100 p-1 mb-1 text-gray-900 tracking-wider flex items-center gap-1.5">
                                    <i class="fa-solid fa-circle-info text-gray-500 text-[11px]"></i>
                                    <span>Divers</span>
                                </p>
                                <p><span class="font-semibold">N° OT :</span> {{ dossier.numero_ot || dossier.id }}</p>
                                <p><span class="font-semibold">Immatriculation :</span> {{ dossier.vehicule?.immatriculation }}</p>
                                <p><span class="font-semibold">Marque :</span> {{ dossier.vehicule?.marque }}</p>
                                <p><span class="font-semibold">Type :</span> {{ dossier.vehicule?.modele }}</p>
                                <p><span class="font-semibold">Kilométrages :</span> {{ dossier.kilometrage || 'N/A' }}</p>
                            </div>
                        </div>
                        
                        <div class="border-x border-b border-gray-900 px-3 py-1 text-xs mb-3 -mt-3 rounded-b-lg bg-gray-50/30">
                            <span class="font-semibold">N° Chassis :</span> <span class="font-mono">{{ dossier.vehicule?.vin || 'N/A' }}</span>
                        </div>

                        <!-- Tableau REGROUPÉ PAR FAMILLE (Consultation) -->
                        <div class="mb-3">
                            <div class="bg-gray-900 text-white px-3 py-1 rounded-t-lg">
                                <p class="text-xs font-bold uppercase tracking-wider flex items-center gap-2">
                                    <i class="fa-solid fa-list-check text-gray-400 text-[11px]"></i>
                                    <span>Prestations & Pièces validées par famille</span>
                                </p>
                            </div>

                            <table class="min-w-full border-collapse border border-gray-900 text-xs">
                                <thead>
                                    <tr class="bg-gray-100 border-b border-gray-900 text-center font-semibold">
                                        <th class="border-r border-gray-900 p-1 w-16">Quantité</th>
                                        <th class="border-r border-gray-900 p-1 text-left">Désignation / Réf</th>
                                        <th class="border-r border-gray-900 p-1 w-20">PU Net</th>
                                        <th class="border-r border-gray-900 p-1 w-16">Remise</th>
                                        <th class="border-r border-gray-900 p-1 w-20">TVA</th>
                                        <th class="border-r border-gray-900 p-1 w-24">Montant HT</th>
                                        <th class="p-1 w-24">Choix Client</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template v-for="groupe in lignesGroupesParFamille" :key="groupe.famille">
                                        <!-- EN-TÊTE DE LA FAMILLE -->
                                        <tr class="bg-gray-200/80 border-y border-gray-900 font-bold">
                                            <td colspan="7" class="px-3 py-1 text-gray-900 uppercase tracking-wider text-[11px]">
                                                <i class="fa-solid fa-layer-group text-slate-600 mr-1.5"></i>
                                                <span>{{ groupe.famille }}</span>
                                            </td>
                                        </tr>

                                        <!-- LIGNES DE LA FAMILLE -->
                                        <tr v-for="ligne in groupe.lignes" :key="ligne.id" :class="{'bg-gray-50 opacity-50 print:opacity-100': !ligne.is_accepted}" class="border-b border-gray-300 text-center hover:bg-gray-50/50">
                                            <td class="border-r border-gray-900 p-1 font-medium">{{ ligne.quantite }}</td>
                                            <td class="border-r border-gray-900 p-1 text-left">
                                                <span class="font-medium text-gray-900">{{ ligne.designation }}</span>
                                                <span v-if="ligne.sous_famille" class="text-[10px] text-gray-500 font-semibold ml-1">({{ ligne.sous_famille }})</span>
                                                <span v-if="ligne.reference_piece" class="block text-[10px] text-gray-500 font-mono">Réf : {{ ligne.reference_piece }}</span>
                                            </td>
                                            <td class="border-r border-gray-900 p-1 text-right">{{ Number(ligne.pu_net).toLocaleString() }} F</td>
                                            <td class="border-r border-gray-900 p-1 text-right">{{ Number(ligne.remise || 0) }} %</td>
                                            <td class="border-r border-gray-900 p-1 text-center">
                                                <span v-if="ligne.ne_pas_appliquer_tva" class="text-amber-600 font-semibold bg-amber-50 px-1 py-0.5 rounded border border-amber-200 text-[10px]">Exonéré</span>
                                                <span v-else class="text-gray-600">{{ tauxLigne(ligne) }}%</span>
                                            </td>
                                            <td class="border-r border-gray-900 p-1 text-right font-bold text-gray-900">{{ Number(ligne.montant_ht).toLocaleString() }} F</td>
                                            <td class="p-1 text-center">
                                                <span v-if="ligne.is_accepted" class="px-2 py-0.5 bg-emerald-100 text-emerald-800 rounded font-bold text-[10px]">
                                                    Accepté
                                                </span>
                                                <span v-else class="px-2 py-0.5 bg-rose-100 text-rose-800 rounded font-bold text-[10px]">
                                                    Refusé
                                                </span>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <!-- Totaux -->
                        <div class="flex justify-end mb-3" v-if="dossier.devis.lignes && dossier.devis.lignes.length > 0">
                            <div class="w-72 border border-gray-900 text-xs rounded-lg overflow-hidden shadow-sm">
                                <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-gray-50">
                                    <span class="font-semibold text-gray-700">Total HT (Accepté)</span>
                                    <span class="font-medium">
                                        {{ dossier.devis.lignes.filter(l => l.is_accepted).reduce((acc, l) => acc + Number(l.montant_ht), 0).toLocaleString() }} F
                                    </span>
                                </div>
                                <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-white">
                                    <span class="font-semibold text-gray-700">Total Remises</span>
                                    <span class="font-medium">
                                        {{ totauxAcceptes.remises.toLocaleString() }} F
                                    </span>
                                </div>
                                <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-white">
                                    <span class="font-semibold text-gray-700">TVA Totale</span>
                                    <span class="font-medium">
                                        {{ dossier.devis.lignes.filter(l => l.is_accepted).reduce((acc, l) => acc + (Number(l.montant_ttc) - Number(l.montant_ht)), 0).toLocaleString() }} F
                                    </span>
                                </div>
                                <div class="flex justify-between border-b border-gray-900 px-3 py-1 bg-gray-50">
                                    <span class="font-semibold text-gray-700">Petite fourniture <span v-if="totauxAcceptes.manuel" class="text-[10px] font-normal text-gray-500">(saisie)</span><span v-else class="text-[10px] font-normal text-gray-500">(3 %)</span></span>
                                    <span class="font-medium">{{ totauxAcceptes.pf.toLocaleString() }} F</span>
                                </div>
                                <div class="flex justify-between px-3 py-1.5 font-black bg-gray-200 text-sm text-gray-900">
                                    <span>Total TTC à Payer</span>
                                    <span class="text-[#E11D48]">
                                        {{ totauxAcceptes.ttc.toLocaleString() }} F
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Conditions -->
                        <div class="border border-gray-900 p-2 text-xs mb-3 rounded-lg bg-rose-50/30 border-rose-200">
                            <p class="font-bold underline text-[#E11D48] mb-0.5 uppercase tracking-wider">NB :</p>
                            <p class="font-bold text-gray-900 tracking-wide">PAYER UNE AVANCE DE 70% AVANT TRAVAUX</p>
                        </div>

                        <!-- Mises en garde -->
                        <div class="text-[10px] leading-snug text-gray-700 mb-3 space-y-1">
                            <p><span class="font-bold text-[#E11D48]">(*)</span> Ce devis est valable <span class="font-semibold">15 jours</span> à compter de sa réception. Passé ce délai sans réaction de votre part, il ne sera plus valable et les prix des pièces pourront être révisés.</p>
                            <p><span class="font-bold text-[#E11D48]">(**)</span> Si, <span class="font-semibold">3 jours</span> après la réception de ce devis, nous n'avons reçu aucune réponse de votre part et que votre véhicule se trouve toujours dans notre garage sous notre responsabilité, des frais de gardiennage de <span class="font-semibold">3 000 F CFA par jour</span> vous seront facturés.</p>
                        </div>

                        <!-- Pied de page -->
                        <div class="mt-2 pt-2 border-t border-gray-300 text-[9px] text-center text-gray-500 space-y-0.5">
                            <p>Siège : Yopougon Zone Industrielle & Terminus 27 NCC : 1113876 J - RCCM : CI- ABJ-2012-B-5126</p>
                            <p>Régime d'imposition : Taxe d'Etat de l'Entreprenant (TEE)</p>
                            <p>Tel : 25 23 01 90 86 / 07 08 38 83 25/ 05 44 10 00 78 E-mail : garagekagnan@gmail.com</p>
                        </div>

                    </div>

                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
@media print {
    @page {
        size: A4 portrait;
        margin: 8mm;
    }

    body {
        background: white !important;
        color: black !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    nav, header, aside, footer, .print\:hidden {
        display: none !important;
    }

    .min-h-screen {
        min-height: auto !important;
        padding: 0 !important;
        background: white !important;
    }

    .invoice-sheet {
        box-shadow: none !important;
        border: none !important;
        padding: 0 !important;
        margin: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
    }
}
</style>