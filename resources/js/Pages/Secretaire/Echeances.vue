<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PRIORITES, STATUTS, dateHeure, etatDelai } from '@/constants/secretariat';

const props = defineProps({
    taches: { type: Array, default: () => [] },
    vehicules: { type: Array, default: () => [] },
});

const page = usePage();
const moi = computed(() => page.props.auth.user);
const maintenant = ref(Date.now());
let horloge;
onMounted(() => { horloge = window.setInterval(() => { maintenant.value = Date.now(); }, 30000); });
onBeforeUnmount(() => window.clearInterval(horloge));

const finDeJournee = (decalageJours = 0) => {
    const date = new Date(maintenant.value);
    date.setHours(23, 59, 59, 999);
    date.setDate(date.getDate() + decalageJours);
    return date.getTime();
};

const groupes = computed(() => {
    const resultats = [
        { cle: 'retard', titre: 'En retard', icone: 'fa-triangle-exclamation', couleur: 'text-red-600', taches: [] },
        { cle: 'aujourdhui', titre: "Aujourd'hui", icone: 'fa-sun', couleur: 'text-amber-600', taches: [] },
        { cle: 'semaine', titre: '7 prochains jours', icone: 'fa-calendar-week', couleur: 'text-[#0B0F19]', taches: [] },
        { cle: 'plus_tard', titre: 'Plus tard', icone: 'fa-calendar', couleur: 'text-gray-500', taches: [] },
    ];

    for (const tache of props.taches) {
        const echeance = new Date(tache.echeance).getTime();
        if (echeance < maintenant.value) resultats[0].taches.push(tache);
        else if (echeance <= finDeJournee()) resultats[1].taches.push(tache);
        else if (echeance <= finDeJournee(7)) resultats[2].taches.push(tache);
        else resultats[3].taches.push(tache);
    }

    return resultats;
});

const compteurs = computed(() => ({
    retard: groupes.value[0].taches.length,
    aujourdhui: groupes.value[1].taches.length,
    total: props.taches.length,
}));

const typesEcheancesVehicules = [
    { cle: 'expiration_assurance', titre: 'Assurances', icone: 'fa-shield-halved' },
    { cle: 'expiration_sicta', titre: 'Visites techniques SICTA', icone: 'fa-clipboard-check' },
    { cle: 'vidange', titre: 'Vidanges', icone: 'fa-oil-can' },
];

const echeancesVehicules = computed(() => typesEcheancesVehicules.map((type) => ({
    ...type,
    vehicules: props.vehicules.flatMap((vehicule) => {
        const nom = [vehicule.marque, vehicule.modele].filter(Boolean).join(' ');
        const commun = {
            id: vehicule.id,
            immatriculation: vehicule.immatriculation || 'Immatriculation non renseignée',
            nom: nom || 'Véhicule',
        };

        if (type.cle === 'vidange') {
            if (vehicule.kilometrage_prochaine_vidange === null) return [];
            const kilometresRestants = Number(vehicule.kilometrage_prochaine_vidange) - Number(vehicule.kilometrage_actuel_effectif || 0);

            return [{
                ...commun,
                detail: `Prochaine vidange à ${Number(vehicule.kilometrage_prochaine_vidange).toLocaleString('fr-FR')} km`,
                statut: kilometresRestants < 0
                    ? `Dépassée de ${Math.abs(kilometresRestants).toLocaleString('fr-FR')} km`
                    : `${kilometresRestants.toLocaleString('fr-FR')} km restants`,
                classe: kilometresRestants <= 100
                    ? 'bg-red-100 text-red-700'
                    : kilometresRestants <= 200
                        ? 'bg-orange-100 text-orange-800'
                        : kilometresRestants <= 300
                            ? 'bg-amber-100 text-amber-800'
                            : 'bg-emerald-100 text-emerald-700',
                urgence: kilometresRestants,
            }];
        }

        const date = vehicule[type.cle];
        if (!date) return [];
        const jourEcheance = new Date(`${date}T00:00:00`);
        const jourActuel = new Date(maintenant.value);
        jourActuel.setHours(0, 0, 0, 0);
        const joursRestants = Math.round((jourEcheance.getTime() - jourActuel.getTime()) / 86400000);

        return [{
            ...commun,
            detail: jourEcheance.toLocaleDateString('fr-FR', { day: '2-digit', month: 'long', year: 'numeric' }),
            statut: joursRestants < 0
                ? `Expirée depuis ${Math.abs(joursRestants)} jour${joursRestants < -1 ? 's' : ''}`
                : joursRestants === 0
                    ? 'Expire aujourd’hui'
                    : `Expire dans ${joursRestants} jour${joursRestants > 1 ? 's' : ''}`,
            classe: joursRestants <= 5
                ? 'bg-red-100 text-red-700'
                : joursRestants <= 30
                    ? 'bg-amber-100 text-amber-800'
                    : 'bg-emerald-100 text-emerald-700',
            urgence: joursRestants,
        }];
    }).sort((a, b) => a.urgence - b.urgence),
})).filter((type) => type.vehicules.length));
</script>

<template>
    <Head title="Voir les échéances" />
    <AuthenticatedLayout>
        <div class="sg-page">
            <div class="sg-orbs" aria-hidden="true">
                <span class="sg-orb sg-orb-1"></span>
                <span class="sg-orb sg-orb-2"></span>
                <span class="sg-orb sg-orb-3"></span>
            </div>

            <div class="mx-auto max-w-5xl space-y-6 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
                <header class="sg-glass sg-glass-dark sg-rise overflow-hidden p-5 sm:p-7">
                    <span class="absolute left-0 top-0 h-1 w-20 rounded-br-full bg-[#E11D48]"></span>
                    <div class="flex flex-col gap-6 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex items-center gap-4">
                            <span class="sg-tile sg-tile-red h-12 w-12 text-lg">
                                <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                            </span>
                            <div class="min-w-0">
                                <p class="text-xs font-bold uppercase tracking-widest text-white/50">Secrétariat</p>
                                <h1 class="text-2xl font-black tracking-tight sm:text-3xl">Voir les échéances</h1>
                                <p class="mt-0.5 text-sm text-white/60">Les délais de vos tâches ouvertes, classés par urgence.</p>
                            </div>
                        </div>
                        <dl class="grid grid-cols-3 gap-2 sm:gap-3">
                            <div class="rounded-2xl bg-white/10 px-3 py-3 ring-1 ring-white/10 sm:px-5">
                                <dt class="text-[11px] font-bold uppercase tracking-wide text-white/50">En retard</dt>
                                <dd class="sg-stat-value mt-1" :class="compteurs.retard ? 'text-rose-400' : 'text-white'">{{ compteurs.retard }}</dd>
                            </div>
                            <div class="rounded-2xl bg-white/10 px-3 py-3 ring-1 ring-white/10 sm:px-5">
                                <dt class="text-[11px] font-bold uppercase tracking-wide text-white/50">Aujourd'hui</dt>
                                <dd class="sg-stat-value mt-1 text-amber-300">{{ compteurs.aujourdhui }}</dd>
                            </div>
                            <div class="rounded-2xl bg-white/10 px-3 py-3 ring-1 ring-white/10 sm:px-5">
                                <dt class="text-[11px] font-bold uppercase tracking-wide text-white/50">À venir</dt>
                                <dd class="sg-stat-value mt-1">{{ compteurs.total }}</dd>
                            </div>
                        </dl>
                    </div>
                </header>

                <div class="flex justify-end">
                    <Link :href="route('secretaire.index')" class="sg-btn sg-btn-glass">
                        <i class="fa-solid fa-list-check" aria-hidden="true"></i>Mes tâches
                    </Link>
                </div>

                <div v-if="!taches.length && !echeancesVehicules.length" class="sg-empty sg-rise px-6 py-14 text-center">
                    <span class="sg-tile mx-auto h-14 w-14 text-2xl text-emerald-500">
                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                    </span>
                    <p class="mt-4 text-lg font-black text-[#0B0F19]">Aucune échéance à venir</p>
                    <p class="mt-1 text-sm text-gray-500">Les délais des nouvelles tâches apparaîtront ici.</p>
                </div>

                <section
                    v-for="(groupe, index) in groupes.filter((item) => item.taches.length)"
                    :key="groupe.cle"
                    class="sg-rise space-y-3"
                    :style="{ '--d': `${80 + index * 70}ms` }"
                >
                    <h2 class="sg-section-title px-1" :class="groupe.couleur">
                        <i class="fa-solid" :class="groupe.icone" aria-hidden="true"></i>
                        {{ groupe.titre }}
                        <span class="sg-chip bg-white/80 text-gray-500">{{ groupe.taches.length }}</span>
                        <span class="ml-2 h-px flex-1 bg-gradient-to-r from-[#0B0F19]/10 to-transparent"></span>
                    </h2>
                    <article
                        v-for="tache in groupe.taches"
                        :key="tache.id"
                        class="sg-glass sg-task border-l-4"
                        :class="{
                            'border-l-red-500': etatDelai(tache, maintenant).niveau === 'retard',
                            'border-l-amber-400': ['urgent', 'proche'].includes(etatDelai(tache, maintenant).niveau),
                            'border-l-gray-200': etatDelai(tache, maintenant).niveau === 'ok',
                        }"
                    >
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-3 p-4 sm:p-5">
                            <div class="min-w-0 flex-1">
                                <h3 class="text-[15px] font-black text-[#0B0F19]">{{ tache.titre }}</h3>
                                <p v-if="tache.instructions" class="mt-1 line-clamp-2 whitespace-pre-line text-sm text-gray-500">{{ tache.instructions }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="sg-chip" :class="PRIORITES[tache.priorite]?.classe">{{ PRIORITES[tache.priorite]?.label }}</span>
                                <span class="sg-chip" :class="STATUTS[tache.statut]?.classe">{{ STATUTS[tache.statut]?.label }}</span>
                            </div>
                            <div class="w-full border-t border-[#0B0F19]/5 pt-3 text-xs sm:flex sm:items-center sm:justify-between sm:gap-4">
                                <span class="inline-flex items-center gap-1.5 text-gray-500">
                                    <i class="fa-regular fa-calendar" aria-hidden="true"></i>{{ dateHeure(tache.echeance) }}
                                </span>
                                <span class="mt-1 inline-flex items-center gap-1.5 font-bold sm:mt-0" :class="etatDelai(tache, maintenant).classe">
                                    <i class="fa-regular fa-hourglass-half" aria-hidden="true"></i>{{ etatDelai(tache, maintenant).texte }}
                                </span>
                            </div>
                        </div>
                    </article>
                </section>

                <section v-if="echeancesVehicules.length" class="space-y-5">
                    <div class="flex items-center gap-3">
                        <span class="sg-tile sg-tile-red h-10 w-10">
                            <i class="fa-solid fa-car" aria-hidden="true"></i>
                        </span>
                        <div>
                            <h2 class="text-lg font-black text-[#0B0F19]">Échéances des véhicules</h2>
                            <p class="text-sm text-gray-500">Assurances, visites techniques SICTA et vidanges.</p>
                        </div>
                    </div>

                    <div class="grid gap-5 lg:grid-cols-3">
                        <section
                            v-for="type in echeancesVehicules"
                            :key="type.cle"
                            class="sg-glass sg-glass-strong overflow-hidden"
                        >
                            <h3 class="flex items-center gap-2 border-b border-[#0B0F19]/5 px-4 py-3 font-black text-[#0B0F19]">
                                <i class="fa-solid" :class="type.icone" aria-hidden="true"></i>
                                {{ type.titre }}
                                <span class="sg-chip bg-gray-100 text-gray-600">{{ type.vehicules.length }}</span>
                            </h3>
                            <ul class="divide-y divide-[#0B0F19]/5">
                                <li v-for="vehicule in type.vehicules" :key="vehicule.id" class="space-y-1.5 px-4 py-3">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-bold text-[#0B0F19]">{{ vehicule.nom }}</p>
                                            <p class="text-xs text-gray-500">{{ vehicule.immatriculation }}</p>
                                        </div>
                                        <span class="shrink-0 rounded-full px-2 py-1 text-[10px] font-bold" :class="vehicule.classe">{{ vehicule.statut }}</span>
                                    </div>
                                    <p class="text-xs text-gray-600">{{ vehicule.detail }}</p>
                                </li>
                            </ul>
                        </section>
                    </div>
                </section>

                <p class="text-center text-xs text-gray-500">Bonjour {{ moi?.name?.split(' ')[0] }} · Les tâches terminées ne sont pas affichées.</p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style src="../../../css/secretariat-glass.css"></style>
