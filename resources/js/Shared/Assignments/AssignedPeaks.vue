<template>
    <section v-if="spectra.length > 0" :aria-labelledby="headingId">
        <h2
            :id="headingId"
            class="text-lg font-semibold tracking-tight text-gray-900 dark:text-gray-100"
        >
            Assigned peaks
        </h2>
        <p
            v-if="hasAtoms"
            class="mt-1 text-sm text-gray-500 dark:text-gray-400"
        >
            Atoms are numbered in the order of the structure file in the
            sample's download. H3 stands for the hydrogens on atom 3.
        </p>
        <div class="mt-4 grid grid-cols-1 gap-6 md:grid-cols-2">
            <div v-for="item in spectra" :key="item.id" class="min-w-0">
                <h3
                    v-if="datasets.length > 1"
                    class="mb-2 break-words text-sm font-semibold text-gray-700 dark:text-gray-300"
                >
                    {{ item.name }}
                </h3>
                <p
                    v-if="item.acs"
                    class="mb-3 whitespace-pre-wrap break-words text-sm text-gray-800 dark:text-gray-200"
                >
                    {{ item.acs }}
                </p>
                <div
                    v-if="item.peaks.length > 0"
                    class="max-h-96 overflow-y-auto rounded-lg border border-gray-200 dark:border-gray-700"
                >
                    <table class="min-w-full text-left text-sm">
                        <thead
                            class="sticky top-0 bg-gray-50 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300"
                        >
                            <tr>
                                <th scope="col" class="px-3 py-2">
                                    Shift (ppm)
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
                        >
                            <tr v-for="(row, index) in item.peaks" :key="index">
                                <td class="px-3 py-1.5 tabular-nums">
                                    {{ row.peak }}
                                </td>
                                <td class="px-3 py-1.5">{{ row.atom }}</td>
                                <td v-if="item.hasLabels" class="px-3 py-1.5">
                                    {{ row.label }}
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
/** The peaks of public spectra and the atoms they were assigned to. Shows nothing where there are none. */
export default {
    props: {
        datasets: { type: Array, default: () => [] },
        idPrefix: { type: String, default: "public" },
    },
    computed: {
        headingId() {
            return `${this.idPrefix}-assigned-peaks-heading`;
        },
        spectra() {
            return this.datasets
                .filter((dataset) => dataset?.assignments)
                .map(({ id, name, assignments }) => {
                    const peaks = [...(assignments.atom_peaks ?? [])].sort(
                        (a, b) => Number(b.peak) - Number(a.peak)
                    );

                    return {
                        id,
                        name,
                        acs: assignments.acs,
                        peaks,
                        hasLabels: peaks.some((row) => row.label),
                    };
                })
                .sort((a, b) => (a.name > b.name ? 1 : -1));
        },
        hasAtoms() {
            return this.spectra.some((item) => item.peaks.length > 0);
        },
    },
};
</script>
