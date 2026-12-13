/**
 * Work out how many items from the start of a row can be shown before the rest
 * have to be collapsed into an overflow menu.
 *
 * Kept separate from the component that uses it so the decision can be
 * exercised directly: it is pure arithmetic over measured widths, and the
 * awkward cases — a boundary where an item exactly fits, a row that has to make
 * room for the toggle it is about to show — are the ones most worth pinning
 * down in tests.
 *
 * The result depends only on the arguments. Nothing here may read from the row
 * being laid out: its width is a *consequence* of the last decision, so feeding
 * it back in produces a layout that oscillates rather than settles.
 *
 * @param itemWidths Width of each item, in order, as measured while they were
 *                   all on the row.
 * @param available  Room the row has to lay items out in.
 * @param toggleWidth Width of the overflow toggle, needed whenever at least one
 *                    item is collapsed.
 * @param gap        The gap between adjacent items on the row (e.g. a CSS
 *                   `column-gap`), already resolved to pixels. Counted between
 *                   items that take part in layout and once before the toggle
 *                   when items collapse.
 * @param participatesInLayout Which items generate a box on the row, by index.
 *                   An item a theme hides with `display: none` measures zero
 *                   but must not be charged a gap either: flex layout only
 *                   puts gaps between the items it actually lays out, so a
 *                   hidden item in the middle costs nothing, and a hidden
 *                   leading item has no gap after it. Defaults to every item
 *                   participating. A non-participating item's width is ignored
 *                   — it has no box, so whatever was measured for it (margins
 *                   read off a `display: none` element can still parse to a
 *                   number) is not part of the row either.
 * @returns How many leading items to show. Everything after them belongs in the
 *          overflow menu.
 */
export default function countItemsThatFit(
  itemWidths: number[],
  available: number,
  toggleWidth: number,
  gap: number = 0,
  participatesInLayout?: boolean[]
): number {
  const itemCount = itemWidths.length;

  if (itemCount === 0) return 0;

  const gapWidth = Number.isFinite(gap) ? Math.max(0, gap) : 0;
  // Participation is only meaningful when it lines up with the widths. A
  // mismatched (or missing) list is treated as "everything participates",
  // which is the behaviour callers had before this was carried through.
  const hasParticipation = participatesInLayout?.length === itemCount;
  const participates = (index: number) => !hasParticipation || participatesInLayout![index];

  let total = 0;
  let participantCount = 0;

  for (let i = 0; i < itemCount; i++) {
    if (!participates(i)) continue;
    participantCount++;
    total += itemWidths[i];
  }

  total += gapWidth * Math.max(0, participantCount - 1);

  // Everything fits, so no toggle is needed and nothing is held back.
  if (total <= available) return itemCount;

  // Something has to be collapsed, which means the toggle will be shown and
  // has to be paid for out of the same space.
  let used = 0;
  let fits = 0;
  let shownParticipants = 0;

  for (let i = 0; i < itemCount; i++) {
    // A hidden item costs nothing to leave on the row: it generates no box
    // and no gaps, and everything before the item that eventually collapses
    // is on the row anyway. Counting it here keeps `fits` an index into the
    // full list, which is what the caller slices by.
    if (!participates(i)) {
      fits = i + 1;
      continue;
    }

    const gapBeforeItem = shownParticipants > 0 ? gapWidth : 0;

    if (used + gapBeforeItem + itemWidths[i] + gapWidth + toggleWidth > available) break;
    used += gapBeforeItem + itemWidths[i];
    shownParticipants++;
    fits = i + 1;
  }

  return fits;
}
