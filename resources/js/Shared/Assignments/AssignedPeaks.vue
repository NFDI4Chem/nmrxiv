<template>
    <section v-if="spectra.length > 0" :aria-labelledby="headingId">
        <h2
            :id="headingId"
            class="text-lg font-semibold tracking-tight text-gray-900 dark:text-gray-100"
        >
            Assigned peaks
        </h2>
        <p
            v-for="item in spectra.filter(({ assignments }) => assignments.acs)"
            :key="item.id"
            class="mt-2 whitespace-pre-wrap break-words text-sm text-gray-800 dark:text-gray-200"
        >
            <span v-if="datasets.length > 1" class="font-semibold"
                >{{ item.name }}:
            </span>
            {{ item.assignments.acs }}
        </p>

        <div
            v-if="peaks.length > 0"
            class="mt-3 grid grid-cols-1 gap-4"
            :class="{ 'md:grid-cols-2': structureSvg }"
        >
            <div
                v-if="structureSvg"
                class="sticky top-16 z-10 self-start rounded-lg border border-gray-200 bg-white p-2 md:top-6"
            >
                <!-- OCL SVG is generated locally — do not run through sanitizeHtml (it strips <svg>). -->
                <div
                    ref="structure"
                    role="img"
                    aria-label="Structure with numbered carbon atoms"
                    class="assigned-structure flex w-full justify-center [&_svg]:h-auto [&_svg]:max-h-52 [&_svg]:w-full md:[&_svg]:max-h-80"
                    @mouseover="pointAtAtom"
                    @mouseleave="pointed = []"
                    @click="toggleAtom"
                    v-html="structureSvg"
                ></div>
                <p class="mt-1 text-center text-xs text-gray-500">
                    Point at an atom or a peak. Click to select several.
                </p>
            </div>

            <div class="min-w-0">
                <div
                    v-if="structureSvg"
                    class="mb-2 flex min-h-7 flex-wrap items-center gap-2 text-xs"
                >
                    <button
                        v-for="group in nuclei"
                        :key="group.letter"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500"
                        :class="
                            group.all
                                ? group.look.chosen
                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                        "
                        :aria-pressed="group.all"
                        :title="`Select all ${group.look.title} peaks`"
                        @click="toggle(group.rows)"
                    >
                        <span
                            class="h-2.5 w-2.5 rounded-full"
                            :class="group.look.dot"
                        ></span>
                        {{ group.look.title }}
                        <span class="tabular-nums opacity-70">{{
                            group.rows.length
                        }}</span>
                    </button>
                    <button
                        v-if="selected.size > 0"
                        type="button"
                        class="ml-auto font-medium text-teal-700 hover:text-teal-900 dark:text-teal-400"
                        @click="selected = new Set()"
                    >
                        Clear {{ selected.size }} selected
                    </button>
                </div>

                <div
                    ref="list"
                    class="relative max-h-96 overflow-y-auto rounded-lg border border-gray-200 dark:border-gray-700"
                >
                    <table class="min-w-full text-left text-sm">
                        <thead
                            class="sticky top-0 z-[1] bg-gray-50 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300"
                        >
                            <tr>
                                <th
                                    v-if="structureSvg"
                                    scope="col"
                                    class="w-8 py-2 pl-3"
                                >
                                    <span class="sr-only">Select</span>
                                </th>
                                <th scope="col" class="px-3 py-2">Nucleus</th>
                                <th
                                    scope="col"
                                    class="whitespace-nowrap px-3 py-2"
                                >
                                    δ (ppm)
                                </th>
                                <th scope="col" class="px-3 py-2">Atoms</th>
                                <th
                                    v-if="hasLabels"
                                    scope="col"
                                    class="px-3 py-2"
                                >
                                    Label
                                </th>
                                <th
                                    v-if="hasSeveralSpectra"
                                    scope="col"
                                    class="px-3 py-2"
                                >
                                    Spectrum
                                </th>
                            </tr>
                        </thead>
                        <tbody
                            class="divide-y divide-gray-100 text-gray-800 dark:divide-gray-800 dark:text-gray-200"
                            @mouseleave="pointed = []"
                        >
                            <tr
                                v-for="row in peaks"
                                :key="row.key"
                                :data-peak="row.key"
                                :class="rowLook(row)"
                                @mouseenter="pointAtPeak(row)"
                                @click="isLinked(row) && toggle([row])"
                            >
                                <td v-if="structureSvg" class="w-8 py-1.5 pl-3">
                                    <input
                                        v-if="isLinked(row)"
                                        type="checkbox"
                                        class="h-4 w-4 cursor-pointer rounded border-gray-300"
                                        :class="look(row).box"
                                        :checked="selected.has(row.key)"
                                        :aria-label="`${look(row).title} ${
                                            row.peak
                                        } ppm, ${row.atom}`"
                                        @click.stop
                                        @change="toggle([row])"
                                        @focus="pointAtPeak(row)"
                                        @blur="pointed = []"
                                    />
                                </td>
                                <td class="whitespace-nowrap px-3 py-1.5">
                                    <span
                                        v-if="row.letter"
                                        class="inline-block rounded px-1.5 py-0.5 text-xs font-semibold"
                                        :class="look(row).chip"
                                        >{{ look(row).title }}</span
                                    >
                                </td>
                                <td class="px-3 py-1.5 tabular-nums">
                                    {{ row.peak }}
                                </td>
                                <td class="px-3 py-1.5">{{ row.atom }}</td>
                                <td v-if="hasLabels" class="px-3 py-1.5">
                                    {{ row.label }}
                                </td>
                                <td
                                    v-if="hasSeveralSpectra"
                                    class="break-all px-3 py-1.5 text-gray-500"
                                >
                                    {{ row.spectrum }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>
</template>

<script>
import OCL from "openchemlib";
import { assignedPeaks, numberedStructureSvg } from "@/Utils/assignedPeaks";

const LOOKS = {
    H: {
        title: "¹H",
        dot: "border-2 border-sky-500 bg-white",
        chip: "bg-sky-100 text-sky-800",
        box: "text-sky-600 focus:ring-sky-500",
        chosen: "border-sky-300 bg-sky-100 text-sky-900",
        selected: "bg-sky-100 dark:bg-sky-900/40",
        pointed: "bg-sky-50 dark:bg-sky-900/20",
    },
    C: {
        title: "¹³C",
        dot: "bg-amber-500",
        chip: "bg-amber-100 text-amber-900",
        box: "text-amber-600 focus:ring-amber-500",
        chosen: "border-amber-300 bg-amber-100 text-amber-900",
        selected: "bg-amber-100 dark:bg-amber-900/40",
        pointed: "bg-amber-50 dark:bg-amber-900/20",
    },
};

/**
 * The peaks of public spectra and the atoms they were assigned to, beside the
 * structure. Pointing at either lights up the other, and several can be
 * selected. Shows nothing where there are none, and only the peaks where the
 * numbering of the atoms is not known.
 */
export default {
    props: {
        datasets: { type: Array, default: () => [] },
        idPrefix: { type: String, default: "public" },
    },
    data() {
        return {
            pointed: [], // keys of the peaks under the mouse or the focus
            selected: new Set(),
        };
    },
    computed: {
        headingId() {
            return `${this.idPrefix}-assigned-peaks-heading`;
        },
        found() {
            return assignedPeaks(this.datasets);
        },
        spectra() {
            return this.found.spectra;
        },
        peaks() {
            return this.found.peaks;
        },
        hasLabels() {
            return this.peaks.some((row) => row.label);
        },
        /** Whether the nucleus does not tell which spectrum a peak is in. */
        hasSeveralSpectra() {
            const pairs = new Set(
                this.peaks.map((row) => `${row.letter} ${row.spectrum}`)
            );

            return pairs.size > new Set(this.peaks.map((r) => r.letter)).size;
        },
        structureSvg() {
            const smiles = new Set(
                this.spectra
                    .filter(({ assignments }) => assignments.atom_peaks?.length)
                    .map(({ assignments }) => assignments.smiles ?? null)
            );
            const [only] = smiles;

            return smiles.size === 1 && only
                ? numberedStructureSvg(
                      only,
                      this.peaks.flatMap((row) => row.atoms),
                      OCL
                  )
                : "";
        },
        nuclei() {
            return ["H", "C"]
                .map((letter) => {
                    const rows = this.peaks.filter(
                        (row) => row.letter === letter
                    );

                    return {
                        letter,
                        rows,
                        look: LOOKS[letter],
                        all: rows.every((row) => this.selected.has(row.key)),
                    };
                })
                .filter((group) => group.rows.length > 0);
        },
        /** The atoms to mark, by nucleus. */
        lit() {
            const atoms = { H: new Set(), C: new Set() };
            for (const row of this.peaks) {
                if (
                    row.letter &&
                    (this.selected.has(row.key) ||
                        this.pointed.includes(row.key))
                ) {
                    row.atoms.forEach((atom) => atoms[row.letter].add(atom));
                }
            }

            return atoms;
        },
    },
    watch: {
        lit: {
            handler: "light",
            flush: "post",
        },
        datasets() {
            this.pointed = [];
            this.selected = new Set();
        },
    },
    methods: {
        look(row) {
            return LOOKS[row.letter];
        },
        isLinked(row) {
            return Boolean(this.structureSvg) && row.atoms.length > 0;
        },
        rowLook(row) {
            if (!this.isLinked(row)) {
                return "";
            }
            const state = this.selected.has(row.key)
                ? this.look(row).selected
                : this.pointed.includes(row.key)
                ? this.look(row).pointed
                : "";

            return `cursor-pointer ${state}`;
        },
        light() {
            for (const [letter, atoms] of Object.entries(this.lit)) {
                this.$refs.structure
                    ?.querySelectorAll(`.atom-lit-${letter.toLowerCase()}`)
                    .forEach((mark) =>
                        mark.classList.toggle(
                            "is-lit",
                            atoms.has(Number(mark.dataset.atom))
                        )
                    );
            }
        },
        rowsOf(event) {
            const atom = Number(
                event.target?.closest?.(".atom-hit")?.dataset.atom
            );

            return this.peaks.filter((row) => row.atoms.includes(atom));
        },
        pointAtAtom(event) {
            this.pointed = this.rowsOf(event).map((row) => row.key);
        },
        pointAtPeak(row) {
            this.pointed = this.isLinked(row) ? [row.key] : [];
        },
        /** Selects these peaks, or takes them out if all are selected. */
        toggle(rows) {
            const next = new Set(this.selected);
            const all = rows.every((row) => next.has(row.key));
            rows.forEach((row) =>
                all ? next.delete(row.key) : next.add(row.key)
            );
            this.selected = next;
        },
        toggleAtom(event) {
            const rows = this.rowsOf(event);
            if (rows.length > 0) {
                this.toggle(rows);
                this.scrollTo(rows[0]);
            }
        },
        /** Scrolls only inside the table, never the page. */
        scrollTo(row) {
            const list = this.$refs.list;
            const line = list?.querySelector(`[data-peak="${row.key}"]`);
            if (line) {
                list.scrollTop = line.offsetTop - list.clientHeight / 2;
            }
        },
    },
};
</script>

<style>
.assigned-structure .atom-lit-c,
.assigned-structure .atom-lit-h {
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.12s ease;
}

.assigned-structure .atom-lit-c {
    fill: #fbbf24;
}

.assigned-structure .atom-lit-h {
    fill: none;
    stroke: #0ea5e9;
    stroke-width: 2;
}

.assigned-structure .is-lit {
    opacity: 1;
}

.assigned-structure .atom-glow {
    display: none;
}

.assigned-structure .atom-hit {
    cursor: pointer;
}

.assigned-structure .atom-number {
    fill: #475569;
}
</style>
