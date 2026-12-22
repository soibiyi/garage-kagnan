<script setup>
import Modal from '@/Components/Modal.vue';

defineProps({
    show: Boolean,
    url: String,
    title: {
        type: String,
        default: 'Document PDF',
    },
});

defineEmits(['close']);
</script>

<template>
    <Modal :show="show" maxWidth="5xl" @close="$emit('close')">
        <div class="flex items-center justify-between gap-4 border-b border-gray-200 bg-[#F8FAFC] px-5 py-4">
            <div class="min-w-0">
                <h3 class="truncate text-base font-black text-[#0B0F19]">{{ title }}</h3>
                <p class="mt-0.5 text-xs font-medium text-[#8A8D8F]">Affichage intégré à l'application</p>
            </div>
            <button
                type="button"
                aria-label="Fermer le document"
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[#8A8D8F] transition hover:bg-gray-200 hover:text-[#0B0F19]"
                @click="$emit('close')"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <iframe
            v-if="show && url"
            :src="url"
            :title="title"
            class="h-[75vh] w-full border-0 bg-white"
        ></iframe>
    </Modal>
</template>
