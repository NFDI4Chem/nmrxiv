import { markRaw } from 'vue';
import { FileCollection } from 'file-collection';
import init from '@zakodium/nmrium-core-plugins';
import { Filters1DManager, Filters2DManager } from 'nmr-processing';
import { basename } from '../bag/sources.js';
import {
    fileFromPayloadEntry,
    payloadFileRelativePath,
} from './payloadFiles.js';

let sharedCore = null;

/**
 * Same on-load pipeline NMRium's UI uses (workspace default): attach FT /
 * phase filters for FID spectra so initiateDatum1D / reapplyFilters can run.
 */
const ON_LOAD_PROCESSING = {
    autoProcessing: true,
};

/**
 * Shared NMRiumCore instance with default plugins (JEOL, JCAMP, etc.).
 * Marked raw so Vue never Proxy-wraps classes with private fields.
 */
export function getNmriumCore() {
    if (!sharedCore) {
        sharedCore = markRaw(init());
    }

    return sharedCore;
}

/**
 * Collect payload spectrum files and prepare an NMRium state + aggregator
 * that can be passed directly to <NMRium state aggregator />.
 *
 * @param {import('../bag/discover.js').DiscoveredBag} bag
 * @param {object|null} nmriumParsed
 * @param {{ folder?: string|null }} [options] only load files inside this
 *   dataset folder (e.g. "13_c13"); falls back to every file if none match
 * @returns {Promise<{ state: object|null, aggregator: FileCollection|null, warnings: string[], core: object }>}
 */
export async function prepareLocalNmriumFiles(bag, nmriumParsed, options = {}) {
    const warnings = [];
    const core = getNmriumCore();
    const spectrumFiles = [];

    const payload = bag.entries
        .map((entry) => ({
            entry,
            relativePath: payloadFileRelativePath(entry.path),
        }))
        .filter(({ relativePath }) => relativePath);

    let selected = payload;
    if (options.folder) {
        const inFolder = payload.filter(({ relativePath }) =>
            `/${relativePath}`.includes(`/${options.folder}/`),
        );
        if (inFolder.length > 0) {
            selected = inFolder;
        }
    }

    for (const { entry, relativePath } of selected) {
        const blob = await entry.getBlob();
        spectrumFiles.push(fileFromPayloadEntry(blob, relativePath));
    }

    if (spectrumFiles.length === 0) {
        warnings.push('No spectrum files found in the bag payload');

        return { state: null, aggregator: null, warnings, core };
    }

    try {
        const fileCollection = markRaw(new FileCollection());
        await fileCollection.appendFileList(spectrumFiles);
        const { state, aggregator } = await core.read(fileCollection, {
            onLoadProcessing: ON_LOAD_PROCESSING,
        });

        applyOnLoadProcessing(state);

        const spectra = state?.data?.spectra;
        if (!Array.isArray(spectra) || spectra.length === 0) {
            warnings.push('No spectra could be parsed from the bag payload');

            return { state: null, aggregator: null, warnings, core };
        }

        if (nmriumParsed) {
            applyStoredProcessing(state, nmriumParsed);
            mergeStoredAnnotations(state, nmriumParsed, warnings);
        }

        return {
            state: markRaw(state),
            aggregator: markRaw(aggregator),
            warnings,
            core,
        };
    } catch (error) {
        warnings.push(`Failed to parse spectra: ${error.message}`);

        return { state: null, aggregator: null, warnings, core };
    }
}

/**
 * Run the attached auto-processing filter chain (FFT, phase, …) so spectra
 * are frequency-domain before NMRium mounts. Without this, JEOL FIDs stay
 * in the time domain even though filters were registered.
 *
 * @param {object} state
 */
export function applyOnLoadProcessing(state) {
    const spectra = state?.data?.spectra;
    if (!Array.isArray(spectra)) {
        return;
    }

    for (const spectrum of spectra) {
        if (!spectrum?.filters?.length) {
            continue;
        }

        try {
            reapplyFilters(spectrum);
        } catch {
            // Leave FID as-is; user can still process manually in NMRium.
        }
    }
}

/**
 * Process raw signals with the filters saved in the archived .nmrium, so that
 * corrections such as a shift or a phase are kept. Spectra are matched by the
 * path of their files; archived paths may have a longer prefix.
 *
 * @param {object} state
 * @param {object} nmriumParsed
 */
export function applyStoredProcessing(state, nmriumParsed) {
    const loaded = state?.data?.spectra;
    const stored = nmriumParsed?.nmriumState?.data?.spectra;

    if (!Array.isArray(loaded) || !Array.isArray(stored)) {
        return;
    }

    for (const spectrum of loaded.filter(isProcessedSignal)) {
        const files = signalFiles(spectrum);
        const matches = stored.filter(
            (candidate) =>
                isProcessedSignal(candidate) &&
                signalFiles(candidate).some((path) =>
                    files.some((file) => path.endsWith(file)),
                ),
        );
        if (matches.length !== 1) {
            continue;
        }

        const automatic = spectrum.filters;
        try {
            spectrum.filters = structuredClone(matches[0].filters);
            reapplyFilters(spectrum);
        } catch {
            spectrum.filters = automatic;
            reapplyFilters(spectrum);
        }
    }
}

function isProcessedSignal(spectrum) {
    return Boolean(
        spectrum?.filters?.some((filter) => filter?.name?.startsWith('fft')),
    );
}

/** Paths with a leading slash, without the parameter files (acqus, procs, …). */
function signalFiles(spectrum) {
    const files = spectrum?.selector?.files;

    return (Array.isArray(files) ? files : [])
        .map((path) => `/${String(path).replace(/^\/+/, '')}`)
        .filter((path) => /\/(fid|ser|[^/]+\.[^/]+)$/i.test(path));
}

function reapplyFilters(spectrum) {
    if (spectrum.info?.dimension === 2) {
        Filters2DManager.reapplyFilters(spectrum);
    } else {
        Filters1DManager.reapplyFilters(spectrum);
    }
}

/**
 * Copy ranges / peaks / integrals from the archived .nmrium onto freshly
 * parsed spectra, matching by original filename.
 *
 * @param {object} state
 * @param {object} nmriumParsed
 * @param {string[]} warnings
 */
export function mergeStoredAnnotations(state, nmriumParsed, warnings = []) {
    const loaded = state?.data?.spectra;
    const stored = nmriumParsed?.nmriumState?.data?.spectra;

    if (!Array.isArray(loaded) || !Array.isArray(stored)) {
        return;
    }

    const byName = new Map();
    for (const spectrum of stored) {
        const name = spectrum?.info?.name;
        if (name) {
            byName.set(String(name).toLowerCase(), spectrum);
        }

        const files = spectrum?.selector?.files;
        if (Array.isArray(files)) {
            for (const filePath of files) {
                byName.set(basename(String(filePath)).toLowerCase(), spectrum);
            }
        }
    }

    let merged = 0;
    for (const spectrum of loaded) {
        const candidates = [
            spectrum?.info?.name,
            spectrum?.display?.name,
            ...(Array.isArray(spectrum?.selector?.files)
                ? spectrum.selector.files.map((f) => basename(String(f)))
                : []),
        ]
            .filter(Boolean)
            .map((n) => String(n).toLowerCase());

        let match = null;
        for (const candidate of candidates) {
            match = byName.get(candidate);
            if (match) {
                break;
            }
        }

        if (!match) {
            continue;
        }

        if (match.ranges) {
            spectrum.ranges = structuredClone(match.ranges);
        }
        if (match.peaks) {
            spectrum.peaks = structuredClone(match.peaks);
        }
        if (match.integrals) {
            spectrum.integrals = structuredClone(match.integrals);
        }
        merged += 1;
    }

    if (merged === 0 && stored.length > 0) {
        warnings.push(
            'Could not match stored ranges/peaks onto loaded spectra by filename',
        );
    }
}

/**
 * Rewrite helper kept for unit tests / documentation of the offline contract.
 *
 * @param {object} nmrium
 * @param {File[]} spectrumFiles
 * @returns {object}
 */
export function rewriteNmriumForLocal(nmrium, spectrumFiles) {
    const clone = structuredClone(nmrium);
    const fileByBasename = new Map(
        spectrumFiles.map((f) => [f.name.toLowerCase(), f.name]),
    );

    const spectra = clone?.nmriumState?.data?.spectra;
    if (Array.isArray(spectra)) {
        for (const spectrum of spectra) {
            const files = spectrum?.selector?.files;
            if (!Array.isArray(files)) {
                continue;
            }

            spectrum.selector.files = files.map((filePath) => {
                const name = basename(String(filePath));
                const local = fileByBasename.get(name.toLowerCase());

                return local || name;
            });

            if (spectrum.selector) {
                delete spectrum.selector.root;
            }
        }
    }

    if (clone?.nmriumState?.data) {
        clone.nmriumState.data.sources = [];
    }

    return clone;
}
