<script setup>
import { computed, reactive, ref, watch } from 'vue';
import OwnedLotsTable from '@/Components/OwnedLotsTable.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import SortControl from '@/Components/SortControl.vue';
import ExportButton from '@/Components/ExportButton.vue';
import ShortageLooseDialog from '@/Components/ShortageLooseDialog.vue';
import { t } from '@/i18n';

/**
 * Детали экземпляра: отбор, порядок и выгрузка недостачи над таблицей.
 *
 * В большом наборе деталей под тысячу, и найти среди них недостающие можно
 * было, только пролистав всё. Отбор и порядок — на месте, без запроса: состав
 * уже на странице, а перезагрузка схлопнула бы раскрытые группы.
 *
 * Порядок помнится между заходами, как в разделах; отбор — нет: «только
 * недостача» относится к этому набору, а не к привычке смотреть.
 */
const props = defineProps({
    lots: { type: Array, required: true },
    /** Пункты выгрузки недостачи; null — выгружать нечего. */
    shortage: { type: Array, default: null },
    /** Где искать недостающее в свободных; null — кнопки нет. */
    looseSource: { type: String, default: null },
    /** Ключ, под которым помнится порядок: у сборки он свой. */
    memory: { type: String, default: 'brickcollector.sort.set-parts' },
});

const emit = defineEmits(['saved']);

const MEMORY = props.memory;

function remembered() {
    try {
        return JSON.parse(window.localStorage.getItem(MEMORY) ?? 'null');
    } catch {
        return null;
    }
}

const saved = remembered();

const view = reactive({
    lost: false,
    color: null,
    sort: saved?.sort ?? null,
    dir: saved?.dir ?? 'asc',
});

watch(() => [view.sort, view.dir], () => {
    try {
        window.localStorage.setItem(MEMORY, JSON.stringify({ sort: view.sort, dir: view.dir }));
    } catch {
        // Не сохранилось — порядок на странице и так тот, что выбрали.
    }
});

const parts = computed(() => props.lots.filter((lot) => lot.type === 'P'));

// Недостача — то же, что выгружается: засчитанная строка или парная.
const isShort = (lot) => (lot.counts || lot.is_counterpart) && lot.lost_qty > 0;

const hasShortage = computed(() => parts.value.some(isShort));

// Искать в свободных есть что, если недостаёт детали хоть где-то в дереве —
// по правилу выгрузки недостачи: фигурка или поднабор, потерянные целиком,
// ищутся как целое, а не по деталям, и в свободных деталях их не найти.
function missingPart(lots) {
    return lots.some((lot) => {
        const held = lot.counts || lot.is_counterpart;

        if (lot.type === 'P') {
            return held && lot.lost_qty > 0;
        }

        if (held && lot.lost_qty >= lot.qty) {
            return false;
        }

        return missingPart(lot.children ?? []);
    });
}

const canFind = computed(() => props.looseSource !== null && missingPart(props.lots));

const finder = ref(null);

const colourOptions = computed(() => {
    const seen = new Map();

    for (const lot of parts.value) {
        if (! seen.has(lot.color_id)) {
            seen.set(lot.color_id, { value: lot.color_id, label: lot.color_name ?? String(lot.color_id), rgb: lot.color_rgb });
        }
    }

    return [...seen.values()].sort((a, b) => a.label.localeCompare(b.label));
});

const sortOptions = computed(() => [
    { value: 'id', label: t('sort.id') },
    { value: 'color', label: t('sort.color') },
    { value: 'qty', label: t('sort.qty') },
]);

const byNumber = (a, b) => a.item_id.localeCompare(b.item_id, undefined, { numeric: true });

const compare = {
    id: byNumber,
    color: (a, b) => (a.color_name ?? '').localeCompare(b.color_name ?? '') || byNumber(a, b),
    qty: (a, b) => a.qty - b.qty || byNumber(a, b),
};

const shown = computed(() => {
    const rows = parts.value.filter((lot) => (! view.lost || isShort(lot))
        && (view.color === null || view.color === '' || String(lot.color_id) === String(view.color)));

    const order = compare[view.sort] ?? compare.id;
    const sign = view.dir === 'desc' ? -1 : 1;

    return [...rows].sort((a, b) => sign * order(a, b));
});

// Отметили «только недостачу», а потом вернули всё на место — отбор должен
// сняться сам, иначе таблица опустеет без видимой причины.
watch(hasShortage, (value) => {
    if (! value) {
        view.lost = false;
    }
});
</script>

<template>
    <div>
        <div class="d-flex flex-wrap align-items-end gap-2 p-2 border-bottom">
            <div v-if="hasShortage" class="form-check mb-2">
                <input id="setPartsLost" v-model="view.lost" class="form-check-input" type="checkbox" />
                <label class="form-check-label" for="setPartsLost">{{ t('collection.lost_only') }}</label>
            </div>

            <!-- Цвет уступает место: порядку нужна вся его ширина («По умолчанию»
                 и кнопка направления), а название цвета можно и обрезать. -->
            <div style="flex: 1 1 6.5rem; min-width: 6.5rem; max-width: 12rem">
                <label for="setPartsColour" class="form-label">{{ t('lot.color') }}</label>
                <SearchSelect
                    id="setPartsColour"
                    v-model="view.color"
                    :options="colourOptions"
                    :placeholder="t('catalog.any')"
                />
            </div>

            <SortControl
                id="setPartsSort"
                v-model:by="view.sort"
                v-model:dir="view.dir"
                :options="sortOptions"
            />

            <!-- Только значки, подписи — в подсказках: две кнопки с подписями
                 не помещались в строку фильтров набора и уходили на следующую. -->
            <div v-if="canFind || shortage" class="ms-auto d-flex gap-2">
                <button
                    v-if="canFind"
                    type="button"
                    class="btn btn-outline-secondary px-2"
                    :title="t('collection.find_in_loose')"
                    :aria-label="t('collection.find_in_loose')"
                    @click="finder.open()"
                >
                    <i class="mdi mdi-magnify"></i>
                </button>
                <ExportButton v-if="shortage" :items="shortage" :title="t('collection.export_shortage')" />
            </div>
        </div>

        <OwnedLotsTable :lots="shown" @saved="emit('saved', $event)" />

        <ShortageLooseDialog v-if="looseSource" ref="finder" :source="looseSource" />

        <p v-if="! shown.length" class="text-body-secondary p-3 mb-0">{{ t('catalog.nothing_found') }}</p>
    </div>
</template>
