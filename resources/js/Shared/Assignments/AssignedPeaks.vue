<template>
    <section v-if="spectra.length > 0" :aria-labelledby="headingId">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4">
            <h2
                :id="headingId"
                class="text-lg font-semibold tracking-tight text-gray-900 dark:text-gray-100"
            >
                Assigned peaks
            </h2>
            <p
                v-if="structureSvg"
                class="text-sm text-gray-500 dark:text-gray-400"
            >
                Point at a peak or an atom to see what belongs together. Click
                to keep it.
            </p>
        </div>

        <div
            class="mt-4 grid grid-cols-1 gap-4"
            :class="{ 'md:grid-cols-2': structureSvg }"
        >
            <div
                v-if="structureSvg"
                class="sticky top-16 z-10 flex items-center justify-center self-start rounded-lg border border-gray-200 bg-white p-2 md:top-6"
            >
                <!-- OCL SVG is generated locally — do not run through sanitizeHtml (it strips <svg>). -->
                <div
                    ref="structure"
                    role="img"
                    aria-label="Structure with numbered carbon atoms"
                    class="assigned-structure flex w-full justify-center [&_svg]:h-auto [&_svg]:max-h-52 [&_svg]:w-full md:[&_svg]:max-h-80"
                    @mouseover="pointAtAtom"
                    @mouseleave="pointed = null"
                    @click="keepAtom"
                    v-html="structureSvg"
                ></div>
            </div>

            <div
                class="grid min-w-0 content-start gap-4"
                :class="
                    structureSvg && spectra.length > 1
                        ? 'grid-cols-1 min-[480px]:grid-cols-2 md:grid-cols-1 xl:grid-cols-2'
                        : structureSvg
                        ? 'grid-cols-1'
                        : 'grid-cols-1 md:grid-cols-2'
                "
            >
                <div v-for="item in spectra" :key="item.id" class="min-w-0">
                    <h3
                        class="mb-2 truncate text-sm font-semibold text-gray-700 dark:text-gray-300"
                        :title="item.name"
                    >
                        {{ item.nucleus ?? item.name }}
                        <span
                            v-if="item.nucleus && datasets.length > 1"
                            class="ml-1 font-normal text-gray-500 dark:text-gray-400"
                            >{{ item.name }}</span
                        >
                    </h3>
                    <p
                        v-if="item.acs"
                        class="mb-3 whitespace-pre-wrap break-words text-sm text-gray-800 dark:text-gray-200"
                    >
                        {{ item.acs }}
                    </p>
                    <div
                        v-if="item.peaks.length > 0"
                        class="max-h-80 overflow-y-auto rounded-lg border border-gray-200 dark:border-gray-700"
                    >
                        <table class="min-w-full text-left text-sm">
                            <thead
                                class="sticky top-0 bg-gray-50 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="w-1/3 whitespace-nowrap px-3 py-2"
                                    >
                                        δ (ppm)
                                    </th>
                                    <th scope="col" class="px-3 py-2">Atoms</th>
                                    <th
                                        v-if="item.hasLabels"
                                        scope="col"
                                        class="px-3 py-2"
                                    >
                                        Label
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-gray-100 text-gray-800 dark:divide-gray-800 dark:text-gray-200"
                                @mouseleave="pointed = null"
                            >
                                <tr
                                    v-for="row in item.peaks"
                                    :key="row.key"
                                    :data-peak="row.key"
                                    :tabindex="isLinked(row) ? 0 : undefined"
                                    :aria-selected="
                                        isLinked(row) ? isLit(row) : undefined
                                    "
                                    :class="[
                                        isLinked(row) &&
                                            'cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-teal-500',
                                        isLit(row) &&
                                            'bg-yellow-100 dark:bg-yellow-900/40',
                                    ]"
                                    @mouseenter="pointAtPeak(row)"
                                    @focus="pointAtPeak(row)"
                                    @blur="pointed = null"
                                    @click="keepPeak(row)"
                                    @keydown.enter.prevent="keepPeak(row)"
                                    @keydown.space.prevent="keepPeak(row)"
                                >
                                    <td class="px-3 py-1.5 tabular-nums">
                                        {{ row.peak }}
                                    </td>
                                    <td class="px-3 py-1.5">{{ row.atom }}</td>
                                    <td
                                        v-if="item.hasLabels"
                                        class="px-3 py-1.5"
                                    >
                                        {{ row.label }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>

<script>
import OCL from "openchemlib";
import { assignedSpectra, numberedStructureSvg } from "@/Utils/assignedPeaks";

/**
 * The peaks of public spectra and the atoms they were assigned to, beside the
 * structure. Pointing at either lights up the other. Shows nothing where there
 * are none, and only the peaks where the numbering of the atoms is not known.
 */
export default {
    props: {
        datasets: { type: Array, default: () => [] },
        idPrefix: { type: String, default: "public" },
    },
    data() {
        return {
            pointed: null, // what the mouse or the focus is on: { atoms, letter }
            kept: null, // the same, after a click
        };
    },
    computed: {
        headingId() {
            return `${this.idPrefix}-assigned-peaks-heading`;
        },
        spectra() {
            return assignedSpectra(this.datasets);
        },
        smiles() {
            const all = this.spectra
                .filter((item) => item.peaks.length > 0)
                .map((item) => item.smiles);

            return new Set(all).size === 1 ? all[0] : null;
        },
        structureSvg() {
            if (!this.smiles) {
                return "";
            }

            return numberedStructureSvg(
                this.smiles,
                this.spectra.flatMap((item) =>
                    item.peaks.flatMap((row) => row.atoms)
                ),
                OCL
            );
        },
        lit() {
            return this.pointed ?? this.kept;
        },
    },
    watch: {
        lit: {
            handler: "light",
            flush: "post",
        },
        structureSvg() {
            this.pointed = this.kept = null;
        },
    },
    methods: {
        isLinked(row) {
            return Boolean(this.structureSvg) && row.atoms.length > 0;
        },
        /** A peak lights up its own atoms, an atom all peaks it has. */
        isLit(row) {
            if (!this.lit || !this.isLinked(row)) {
                return false;
            }

            return this.lit.key
                ? this.lit.key === row.key
                : row.atoms.includes(this.lit.atoms[0]);
        },
        light() {
            const atoms = new Set(this.lit?.atoms ?? []);
            this.$refs.structure
                ?.querySelectorAll(".atom-glow")
                .forEach((glow) =>
                    glow.classList.toggle(
                        "is-lit",
                        atoms.has(Number(glow.dataset.atom))
                    )
                );
        },
        /** An atom with the others that share one of its peaks. */
        atomAt(event) {
            const hit = event.target?.closest?.(".atom-hit");
            const atom = hit ? Number(hit.dataset.atom) : null;
            const shared = this.spectra.flatMap((item) =>
                item.peaks
                    .map((row) => row.atoms)
                    .filter((atoms) => atoms.includes(atom))
            );

            return shared.length
                ? { key: null, atoms: [...new Set([atom, ...shared.flat()])] }
                : null;
        },
        pointAtAtom(event) {
            this.pointed = this.atomAt(event);
        },
        pointAtPeak(row) {
            this.pointed = this.isLinked(row)
                ? { key: row.key, atoms: row.atoms }
                : null;
        },
        keep(choice) {
            const same =
                choice &&
                this.kept?.key === choice.key &&
                this.kept?.atoms.join() === choice.atoms.join();
            this.kept = same ? null : choice;
        },
        keepPeak(row) {
            if (this.isLinked(row)) {
                this.keep({ key: row.key, atoms: row.atoms });
            }
        },
        keepAtom(event) {
            this.keep(this.atomAt(event));
            this.$nextTick(this.showLitRows);
        },
        /** Scrolls only inside the tables, never the page. */
        showLitRows() {
            for (const item of this.spectra) {
                const row = item.peaks.find((peak) => this.isLit(peak));
                const line =
                    row && this.$el.querySelector(`[data-peak="${row.key}"]`);
                const box = line?.closest(".overflow-y-auto");
                if (box) {
                    box.scrollTop = line.offsetTop - box.clientHeight / 2;
                }
            }
        },
    },
};
</script>

<style>
.assigned-structure .atom-glow {
    opacity: 0;
    transition: opacity 0.12s ease;
}

.assigned-structure .atom-glow.is-lit {
    opacity: 1;
}

.assigned-structure .atom-hit {
    cursor: pointer;
}

.assigned-structure .atom-number {
    fill: #64748b;
}
</style>
