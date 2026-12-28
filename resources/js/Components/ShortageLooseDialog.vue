<script setup>
import axios from 'axios';
import { url } from '@/support/base';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Modal } from 'bootstrap';
import ItemImage from '@/Components/ItemImage.vue';
import ColorDot from '@/Components/ColorDot.vue';
import { notify } from '@/support/toasts';
import { t } from '@/i18n';

/**
 * Loose lots holding what a set or an assembly is missing.
 *
 * Fetched when opened rather than shipped with the page: working it out walks
 * the whole tree and the loose pile, and most visits never ask. Nothing is
 * moved from here — the dialog answers "where do I have one", and the owner
 * goes and gets it.
 */
const props = defineProps({
    /** Where the lots come from: /sets/{id}/shortage/loose or the assembly's. */
    source: { type: String, required: true },
});

const el = ref(null);
let modal = null;

const lots = ref([]);
const loading = ref(false);

async function load() {
    loading.value = true;
    lots.value = [];

    try {
        const { data } = await axios.get(url(props.source));

        lots.value = data.lots;
    } catch {
        notify(t('errors.load_failed'));
    } finally {
        loading.value = false;
    }
}

function open() {
    modal.show();
    load();
}

// A lot opens on its own page, once the dialog has closed: navigating while it
// is open leaves Bootstrap's backdrop greying out the next page.
let pending = null;

function visit(lot) {
    pending = url(`/parts/copy/${lot.entry_id}`);
    modal.hide();
}

function onHidden() {
    if (pending) {
        const href = pending;

        pending = null;
        router.visit(href);
    }
}

defineExpose({ open });

onMounted(() => {
    modal = new Modal(el.value);
    el.value.addEventListener('hidden.bs.modal', onHidden);
});

onBeforeUnmount(() => {
    el.value?.removeEventListener('hidden.bs.modal', onHidden);
    modal?.dispose();
});
</script>

<template>
    <div ref="el" class="modal fade" tabindex="-1" aria-labelledby="shortageLooseTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="shortageLooseTitle" class="modal-title fs-5">{{ t('collection.find_in_loose') }}</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" :aria-label="t('parts.cancel')"></button>
                </div>

                <div class="modal-body">
                    <div v-if="loading" class="text-center text-body-secondary py-3">
                        <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                    </div>

                    <p v-else-if="!lots.length" class="text-body-secondary mb-0">
                        {{ t('collection.find_in_loose_empty') }}
                    </p>

                    <div v-else class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 4rem"></th>
                                    <th>{{ t('lot.item') }}</th>
                                    <th class="text-end text-nowrap">{{ t('collection.in_lot') }}</th>
                                    <th class="text-end text-nowrap">{{ t('collection.needed_here') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="lot in lots" :key="`${lot.entry_id}/${lot.item_id}/${lot.color_id}`">
                                    <td>
                                        <ItemImage
                                            type="P"
                                            :id="lot.item_id"
                                            :color-id="lot.color_id"
                                            :alt="lot.name"
                                        />
                                    </td>
                                    <td>
                                        <a
                                            :href="url(`/parts/copy/${lot.entry_id}`)"
                                            class="line-clamp-2 text-decoration-none"
                                            :title="lot.name"
                                            @click.exact.prevent="visit(lot)"
                                        >
                                            {{ lot.name }}
                                        </a>
                                        <div class="d-flex flex-wrap align-items-center gap-2 mt-1">
                                            <span class="badge text-bg-light border">{{ lot.item_id }}</span>
                                            <ColorDot :rgb="lot.color_rgb" :name="lot.color_name" />
                                        </div>
                                        <div v-if="lot.tags.length" class="d-flex flex-wrap gap-1 mt-1">
                                            <span
                                                v-for="tag in lot.tags"
                                                :key="tag.name"
                                                class="badge"
                                                :class="`text-bg-${tag.color}`"
                                            >
                                                {{ tag.name }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-end fw-semibold">{{ lot.qty }}</td>
                                    <td class="text-end">{{ lot.needed }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                        {{ t('parts.cancel') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
