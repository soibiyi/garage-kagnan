<script setup>
import { computed } from 'vue';
import { Head, useForm, Link, usePage } from '@inertiajs/vue3';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { 
    faUserPen, 
    faArrowLeft, 
    faUser, 
    faEnvelope, 
    faUserShield, 
    faLock,
    faCircleNotch
} from '@fortawesome/free-solid-svg-icons';

// Récupération de l'utilisateur passé par le contrôleur
const props = defineProps({
    user: Object,
});

// Initialisation du formulaire avec les données actuelles de l'utilisateur
const form = useForm({
    name: props.user.name,
    telephone: props.user.telephone || '',
    email: props.user.email,
    password: '',
    role: props.user.role,
    siege: props.user.siege || '',
});

// Seul le super administrateur crée / modifie des comptes administrateurs
const estSuperAdmin = computed(() => !!usePage().props.auth?.user?.is_superadmin);
const estRoleAdmin = computed(() => ['admin', 'superadmin'].includes(form.role));

const submit = () => {
    form.put(route('admin.users.update', props.user.id), {
        onSuccess: () => form.reset('password'),
    });
};
</script>

<template>
  <Head title="Modifier un utilisateur" />
  <div class="kg-internal-theme min-h-screen py-10 px-4 sm:px-6 lg:px-8">
    <div class="max-w-3xl mx-auto">
      
      <!-- Lien retour -->
      <div class="mb-6">
        <Link :href="route('admin.users.index')" 
              class="inline-flex items-center gap-2 text-xs font-semibold text-gray-500 hover:text-gray-900 transition">
          <font-awesome-icon :icon="faArrowLeft" />
          <span>Retour à la liste des collaborateurs</span>
        </Link>
      </div>

      <!-- Carte du formulaire -->
      <div class="bg-white rounded-2xl shadow-xl border border-gray-100 overflow-hidden">
        
        <!-- En-tête de la carte -->
        <div class="p-6 sm:p-8 bg-white border-b border-gray-100 flex items-center gap-4">
          <span class="w-12 h-12 flex items-center justify-center rounded-xl text-white shadow-sm shrink-0" style="background-color: #1A1A1A;">
            <font-awesome-icon :icon="faUserPen" class="text-xl" />
          </span>
          <div>
            <h1 class="text-2xl font-bold" style="color: #1A1A1A;">Modifier le Collaborateur</h1>
            <p class="text-xs text-gray-500 mt-1">Mise à jour des informations de <strong class="text-gray-800">{{ user.name }}</strong></p>
          </div>
        </div>

        <!-- Formulaire -->
        <form @submit.prevent="submit" class="p-6 sm:p-8 space-y-6">
          
          <!-- Nom complet -->
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider mb-2 text-gray-700">
              Nom complet <span class="text-red-500">*</span>
            </label>
            <div class="relative">
              <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-gray-400">
                <font-awesome-icon :icon="faUser" />
              </span>
              <input 
                type="text" 
                v-model="form.name" 
                required 
                placeholder="ex: Jean Dupont"
                class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#C8102E]/20 focus:border-[#C8102E] transition"
                :class="{ 'border-red-500 focus:ring-red-200': form.errors.name }"
              />
            </div>
            <p v-if="form.errors.name" class="mt-1 text-xs text-red-600 font-medium">{{ form.errors.name }}</p>
          </div>

          <div>
            <label class="block text-xs font-bold uppercase tracking-wider mb-2 text-gray-700">
              Téléphone professionnel
              <span v-if="form.role === 'charge_client'" class="text-red-500">*</span>
            </label>
            <input
              type="tel"
              v-model="form.telephone"
              :required="form.role === 'charge_client'"
              autocomplete="tel"
              placeholder="Ex. : +225 07 00 00 00 00"
              class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 placeholder-gray-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#C8102E]/20 focus:border-[#C8102E] transition"
              :class="{ 'border-red-500 focus:ring-red-200': form.errors.telephone }"
            />
            <p v-if="form.role === 'charge_client'" class="mt-1 text-[11px] text-gray-500">
              Ce numéro sera visible par les clients qui vous sont rattachés.
            </p>
            <p v-if="form.errors.telephone" class="mt-1 text-xs text-red-600 font-medium">{{ form.errors.telephone }}</p>
          </div>

          <!-- Adresse Email -->
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider mb-2 text-gray-700">
              Adresse Email <span class="text-red-500">*</span>
            </label>
            <div class="relative">
              <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-gray-400">
                <font-awesome-icon :icon="faEnvelope" />
              </span>
              <input 
                type="email" 
                v-model="form.email" 
                required 
                placeholder="jean.dupont@garage.com"
                class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#C8102E]/20 focus:border-[#C8102E] transition"
                :class="{ 'border-red-500 focus:ring-red-200': form.errors.email }"
              />
            </div>
            <p v-if="form.errors.email" class="mt-1 text-xs text-red-600 font-medium">{{ form.errors.email }}</p>
          </div>

          <!-- Rôle -->
          <div>
            <label class="block text-xs font-bold uppercase tracking-wider mb-2 text-gray-700">
              Rôle dans le Garage <span class="text-red-500">*</span>
            </label>
            <div class="relative">
              <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-gray-400">
                <font-awesome-icon :icon="faUserShield" />
              </span>
              <select 
                v-model="form.role" 
                required 
                class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#C8102E]/20 focus:border-[#C8102E] transition"
                :class="{ 'border-red-500 focus:ring-red-200': form.errors.role }"
              >
                <option value="receptionniste">Réceptionniste (Accueil, état initial, photos)</option>
                <option value="mecanicien">Mécanicien (Essais, diagnostic, réparations)</option>
                <option value="administratif">Administratif (Devis, facturation)</option>
                <option value="charge_client">Chargé de Suivi Client & Relances</option>
                <option value="secretaire">Secrétaire (Tâches confiées par l'administration)</option>
                <option value="magasinier">Magasinier (Gestion des sorties et des sièges)</option>
                <option value="depanneur">Dépanneur (Dépannage uniquement)</option>
                <option value="chauffeur">Chauffeur (Convoyage uniquement)</option>
                <option v-if="estSuperAdmin || form.role === 'admin'" value="admin">Administrateur (Accès total)</option>
                <option v-if="estSuperAdmin" value="superadmin">Super administrateur (Tout voir, supervision, erreurs)</option>
              </select>
            </div>
            <p v-if="form.errors.role" class="mt-1 text-xs text-red-600 font-medium">{{ form.errors.role }}</p>
          </div>

          <!-- Siège d'affectation (pas pour l'administrateur) -->
          <div v-if="!estRoleAdmin">
            <label class="block text-xs font-bold uppercase tracking-wider mb-2 text-gray-700">
              Siège d'affectation <span class="text-red-500">*</span>
            </label>
            <select v-model="form.siege" required
                    class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#C8102E]/20 focus:border-[#C8102E] transition"
                    :class="{ 'border-red-500 focus:ring-red-200': form.errors.siege }">
              <option value="" disabled>Choisir un siège</option>
              <option v-for="(nom, code) in $page.props.sieges" :key="code" :value="code">{{ code }} — {{ nom }}</option>
            </select>
            <p v-if="form.errors.siege" class="mt-1 text-xs text-red-600 font-medium">{{ form.errors.siege }}</p>
          </div>

          <!-- Mot de passe facultatif -->
          <div>
            <div class="flex justify-between items-center mb-2">
              <label class="block text-xs font-bold uppercase tracking-wider text-gray-700">
                Nouveau mot de passe
              </label>
              <span class="text-[11px] text-gray-400 font-medium">Laissez vide si vous ne souhaitez pas le modifier</span>
            </div>
            <div class="relative">
              <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-gray-400">
                <font-awesome-icon :icon="faLock" />
              </span>
              <input 
                type="password" 
                v-model="form.password" 
                placeholder="••••••••"
                class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm text-gray-800 placeholder-gray-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#C8102E]/20 focus:border-[#C8102E] transition"
                :class="{ 'border-red-500 focus:ring-red-200': form.errors.password }"
              />
            </div>
            <p v-if="form.errors.password" class="mt-1 text-xs text-red-600 font-medium">{{ form.errors.password }}</p>
          </div>

          <!-- Actions -->
          <div class="flex items-center justify-end gap-3 pt-6 border-t border-gray-100">
            <Link 
              :href="route('admin.users.index')" 
              class="px-5 py-2.5 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 transition"
            >
              Annuler
            </Link>
            <button 
              type="submit" 
              :disabled="form.processing" 
              class="text-white px-6 py-2.5 rounded-xl text-xs font-semibold transition duration-200 shadow-md hover:shadow-lg disabled:opacity-50 flex items-center gap-2"
              style="background-color: #C8102E;"
            >
              <font-awesome-icon v-if="form.processing" :icon="faCircleNotch" class="animate-spin" />
              <span>{{ form.processing ? 'Mise à jour...' : 'Mettre à jour' }}</span>
            </button>
          </div>

        </form>
      </div>

    </div>
  </div>
</template>