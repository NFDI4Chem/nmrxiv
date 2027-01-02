import { annotateAtomHits } from "@/Utils/predictionHighlight";

const MOST_CHARACTERS = 64; // nmrXiv cuts longer lists of atoms, maybe inside a number

/**
 * "C5, C9" as letter and atom numbers, which count from 1. Null for anything
 * that is not written like this.
 *
 * @param {unknown} text
 * @returns {{ letter: string, atoms: number[] }|null}
 */
export function parseAtoms(text) {
    const parts = String(text ?? "")
        .split(",")
        .map((part) => part.trim());
    if (String(text ?? "").length >= MOST_CHARACTERS) {
        parts.pop();
    }
    const found = parts.map((part) => /^([CH])(\d+)$/.exec(part));
    if (
        !found.length ||
        found.some((match) => !match || match[1] !== found[0][1])
    ) {
        return null;
    }

    return {
        letter: found[0][1],
        atoms: [...new Set(found.map((match) => Number(match[2])))],
    };
}

/**
 * The spectra with assigned peaks, and all their peaks in one list: first
 * protons, then carbons, from high to low shift.
 *
 * @param {object[]} datasets
 */
export function assignedPeaks(datasets) {
    const spectra = (datasets ?? []).filter((dataset) => dataset?.assignments);
    const peaks = spectra.flatMap(({ id, name, assignments }) =>
        (assignments.atom_peaks ?? []).map((row, index) => {
            const parsed = parseAtoms(row.atom);

            return {
                ...row,
                key: `${id}-${index}`,
                spectrum: name,
                letter: parsed?.letter ?? null,
                atoms: parsed?.atoms ?? [],
            };
        })
    );
    const order = { H: 0, C: 1 };
    peaks.sort(
        (a, b) =>
            (order[a.letter] ?? 2) - (order[b.letter] ?? 2) ||
            Number(b.peak) - Number(a.peak)
    );

    return { spectra, peaks };
}

/** The middle of the widest gap between the bonds of an atom, as an angle. */
function freeDirection(angles) {
    if (!angles.length) {
        return -Math.PI / 2;
    }
    const sorted = [...angles].sort((a, b) => a - b);
    let widest = { gap: -1, middle: 0 };
    sorted.forEach((angle, index) => {
        const next = sorted[index + 1] ?? sorted[0] + 2 * Math.PI;
        if (next - angle > widest.gap) {
            widest = { gap: next - angle, middle: (angle + next) / 2 };
        }
    });

    return widest.middle;
}

/**
 * The structure as SVG with an area to point at on each atom and the number of
 * each carbon. The atoms are numbered from 1 in the order of the SMILES.
 * Empty if the peaks name atoms that are not carbons of this structure.
 *
 * @param {string} smiles
 * @param {number[]} named atoms that have a peak
 * @param {typeof import("openchemlib").default} OCL
 */
export function numberedStructureSvg(smiles, named, OCL) {
    let mol;
    try {
        mol = OCL.Molecule.fromSmiles(smiles);
    } catch {
        return "";
    }
    const count = mol.getAllAtoms();
    const elements = Array.from({ length: count }, (_, n) =>
        mol.getAtomLabel(n)
    );
    if (!named.length || named.some((atom) => elements[atom - 1] !== "C")) {
        return "";
    }

    const svg = annotateAtomHits(
        mol.toSVG(420, 320, "assigned-structure", {
            autoCrop: true,
            autoCropMargin: 24,
            suppressChiralText: true,
            suppressCIPParity: true,
            suppressESR: true,
        }),
        elements
    );
    const places = new Map(
        [
            ...svg.matchAll(
                /class="event atom-hit" data-atom="(\d+)"[^>]*cx="([^"]+)" cy="([^"]+)"/g
            ),
        ].map(([, atom, x, y]) => [Number(atom), [Number(x), Number(y)]])
    );
    const numbers = [...places]
        .filter(([atom]) => elements[atom - 1] === "C")
        .map(([atom, [x, y]]) => {
            const angles = Array.from(
                { length: mol.getAllConnAtoms(atom - 1) },
                (_, n) => places.get(mol.getConnAtom(atom - 1, n) + 1)
            )
                .filter(Boolean)
                .map(([nx, ny]) => Math.atan2(ny - y, nx - x));
            const direction = freeDirection(angles);

            return `<text class="atom-number" x="${(
                x +
                13.5 * Math.cos(direction)
            ).toFixed(1)}" y="${(y + 13.5 * Math.sin(direction)).toFixed(
                1
            )}" font-size="8" text-anchor="middle" dominant-baseline="central" pointer-events="none">${atom}</text>`;
        });

    // Below the bonds: a filled spot for a carbon signal, a ring for a proton signal.
    const marks = [...places].map(
        ([atom, [x, y]]) =>
            `<circle class="atom-lit-c" data-atom="${atom}" cx="${x}" cy="${y}" r="6"/>` +
            `<circle class="atom-lit-h" data-atom="${atom}" cx="${x}" cy="${y}" r="8.5"/>`
    );

    return svg
        .replace("</style>", `</style>\n${marks.join("\n")}`)
        .replace("</svg>", `${numbers.join("\n")}\n</svg>`);
}
