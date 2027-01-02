import { annotateAtomHits } from "@/Utils/predictionHighlight";

const MOST_CHARACTERS = 64; // nmrXiv cuts longer lists of atoms, maybe inside a number
const NUCLEI = { C: "¹³C", H: "¹H" };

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
 * The spectra with assigned peaks, ready for the page.
 *
 * @param {object[]} datasets
 */
export function assignedSpectra(datasets) {
    return (datasets ?? [])
        .filter((dataset) => dataset?.assignments)
        .map(({ id, name, assignments }) => {
            const peaks = (assignments.atom_peaks ?? [])
                .map((row, index) => {
                    const parsed = parseAtoms(row.atom);

                    return {
                        ...row,
                        key: `${id}-${index}`,
                        letter: parsed?.letter ?? null,
                        atoms: parsed?.atoms ?? [],
                    };
                })
                .sort((a, b) => Number(b.peak) - Number(a.peak));
            const letters = new Set(peaks.map((row) => row.letter));

            return {
                id,
                name,
                acs: assignments.acs,
                smiles: assignments.smiles ?? null,
                nucleus: letters.size === 1 ? NUCLEI[[...letters][0]] : null,
                peaks,
                hasLabels: peaks.some((row) => row.label),
            };
        })
        .sort((a, b) =>
            String(a.name).localeCompare(String(b.name), undefined, {
                numeric: true,
            })
        );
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
            autoCropMargin: 20,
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
                9 * Math.cos(direction)
            ).toFixed(1)}" y="${(y + 9 * Math.sin(direction)).toFixed(
                1
            )}" font-size="8" text-anchor="middle" dominant-baseline="central" pointer-events="none">${atom}</text>`;
        });

    return svg.replace("</svg>", `${numbers.join("\n")}\n</svg>`);
}
