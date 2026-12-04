<script setup>
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    fiche: Object,
});

const imprimer = () => window.print();
const libelleType = (type) => ({
    piece: 'Pièce',
    main_d_oeuvre: 'Main-d’œuvre',
}[type] || 'Autre');
</script>

<template>
    <Head title="Fiche magasinier - pièces à utiliser" />

    <div class="min-h-screen bg-[#F3F4F6] p-4 sm:p-8 flex flex-col items-center">
        <div class="max-w-3xl w-full flex justify-between items-center mb-6 print:hidden">
            <Link
                :href="route('administration.devis.acceptes')"
                class="inline-flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2 text-xs font-bold text-[#0B0F19] shadow-sm transition hover:border-[#E11D48] hover:text-[#E11D48]"
            >
                <i class="fa-solid fa-arrow-left"></i> Retour
            </Link>
            <button
                type="button"
                @click="imprimer"
                class="flex items-center gap-2 rounded-xl bg-[#E11D48] px-6 py-2.5 text-xs font-bold text-white shadow-lg transition hover:bg-[#BE123C]"
            >
                <i class="fa-solid fa-print"></i> Imprimer / Enregistrer en PDF
            </button>
        </div>

        <main class="w-full max-w-3xl rounded-2xl border border-gray-200 bg-white p-8 text-[#0B0F19] shadow-xl print:border-none print:p-0 print:shadow-none sm:p-12">
            <header class="mb-6 flex items-start justify-between border-b-2 border-[#E11D48] pb-6">
                <div>
                    <span class="kg-logo-noel">
                        <img
                            src="/images/logo-kagnan.png"
                            alt="Garage Kagnan"
                            class="mb-2 h-14 w-auto object-contain object-left"
                        />
                    </span>
                    <p class="text-xs font-medium text-gray-600">Éléments des devis et décision du client</p>
                    <p class="text-xs text-gray-500">Côte d'Ivoire</p>
                </div>
                <div class="text-right">
                    <span class="mb-1 inline-block rounded bg-[#0B0F19] px-3 py-1 text-xs font-black text-white">
                        FICHE MAGASINIER
                    </span>
                    <div class="font-mono text-xs font-bold text-[#0B0F19]">{{ fiche.numero }}</div>
                    <div class="text-xs text-gray-500">Date : {{ fiche.date }}</div>
                </div>
            </header>

            <section class="grid grid-cols-2 gap-4 mb-6 text-xs">
                <div class="rounded-xl border border-gray-200 bg-[#F8FAFC] p-4">
                    <h2 class="mb-2 text-[10px] font-bold uppercase tracking-wider text-[#E11D48]">Dossier de réparation</h2>
                    <p class="font-bold text-[#0B0F19]">Devis accepté #{{ fiche.devis_ids.join(', #') }}</p>
                    <p class="text-gray-600">OT : {{ fiche.dossier.numero_ot || 'N/A' }}</p>
                    <p class="text-gray-600">Immatriculation : {{ fiche.dossier.immatriculation }}</p>
                    <p class="text-gray-600">{{ fiche.dossier.vehicule }}</p>
                </div>
                <div class="rounded-xl border border-gray-200 bg-[#F8FAFC] p-4">
                    <h2 class="mb-2 text-[10px] font-bold uppercase tracking-wider text-[#E11D48]">Client</h2>
                    <p class="font-bold text-[#0B0F19]">{{ fiche.client.nom }}</p>
                    <p class="text-gray-600">{{ fiche.client.telephone || 'Téléphone non renseigné' }}</p>
                    <p class="mt-3 text-gray-600">Pièces à préparer pour la réparation de ce véhicule.</p>
                </div>
            </section>

            <table v-if="fiche.articles.length" class="w-full text-left border-collapse mb-12">
                <thead>
                    <tr class="border-b-2 border-[#E11D48] bg-[#0B0F19] text-[11px] font-black uppercase text-white">
                        <th class="px-3 py-2">Référence</th>
                        <th class="px-3 py-2">Désignation</th>
                        <th class="px-3 py-2">Type</th>
                        <th class="px-3 py-2 text-center">Quantité</th>
                        <th class="px-3 py-2 text-center">Décision client</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 text-xs">
                    <tr v-for="(article, index) in fiche.articles" :key="index">
                        <td class="px-3 py-3 font-mono font-bold text-gray-500">{{ article.reference || '-' }}</td>
                        <td class="px-3 py-3 font-bold text-[#0B0F19]">{{ article.designation }}</td>
                        <td class="px-3 py-3">{{ libelleType(article.type) }}</td>
                        <td class="px-3 py-3 text-center font-black text-[#0B0F19]">{{ Number(article.quantite).toLocaleString() }}</td>
                        <td class="px-3 py-3 text-center">
                            <span
                                class="inline-flex rounded px-2 py-1 text-[10px] font-bold"
                                :class="article.acceptee ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'"
                            >
                                {{ article.acceptee ? 'Acceptée' : 'Refusée' }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="mb-12 rounded-xl border border-[#E11D48]/20 bg-rose-50 p-6 text-center text-sm font-medium text-[#BE123C]">
                Aucun élément n'est enregistré dans les devis de ce dossier.
            </p>

            <footer class="grid grid-cols-3 gap-3 border-t border-dashed border-gray-300 pt-8 text-center text-xs font-bold">
                <div>
                    <div class="mb-12 text-gray-600"> Chargée  client</div>
                    <div class="mx-auto w-40 border-b border-gray-400"></div>
                    <p class="mt-2 text-[9px] font-medium leading-4 text-red-600">
                        Signe uniquement après validation du devis par le client.
                    </p>
                </div>
                <div>
                    <div class="mb-12 text-gray-600"> Comptable</div>
                    <div class="mx-auto w-40 border-b border-gray-400"></div>
                    <p class="mt-2 text-[9px] font-medium leading-4 text-red-600">
                        Signe uniquement après réception du premier versement.
                    </p>
                </div>
                <div>
                    <div class="mb-12 text-gray-600"> Magasinier</div>
                    <div class="mx-auto w-40 border-b border-gray-400"></div>
                    <p class="mt-2 text-[9px] font-medium leading-4 text-red-600">
                        Signe uniquement après validation du devis et réception du premier versement.
                    </p>
                </div>
            </footer>
        </main>
    </div>
</template>

<style>
@media print {
    body {
        background-color: white !important;
    }

    * {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
}
</style>
