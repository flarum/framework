import app from '../app';
import type Mithril from 'mithril';
import type Model from '../Model';
import type { ApiQueryParamsPlural } from '../Store';
import extractText from '../utils/extractText';
import PaginatedListState from '../states/PaginatedListState';
import { isRelation } from './descriptor';
import type ResourceListState from './ResourceListState';

export interface ExportColumn<M extends Model = Model> {
  name: Mithril.Children;
  /** Default: the raw attribute of a described field; any other column without `csv` is left out. */
  csv?: (model: M) => string | number | null;
}

export interface ExportCsvOptions<M extends Model = Model> {
  /** In display order, keyed as in the table's `ItemList`. */
  columns: [string, ExportColumn<M>][];
  /** Default 5000. */
  maxRows?: number;
  /** Called after each page; `total` is null when unknown. */
  onProgress?: (rows: number, total: number | null) => void;
  /** Aborting rejects with an `AbortError`; nothing is downloaded. */
  signal?: AbortSignal;
}

export interface ExportCsvResult {
  rows: number;
  /** More rows matched than `maxRows`. */
  truncated: boolean;
}

/** What a spreadsheet reads as a formula. */
const FORMULA_START = /^(?:\s*[=+\-@]|[\t\r])/;

/** A vnode or an unserializable value is exported empty. */
function jsonCell(value: object): string {
  if ('tag' in value) return '';

  try {
    return JSON.stringify(value) ?? '';
  } catch {
    return '';
  }
}

/** Always quoted: where `;` separates cells, an unquoted `x;=1+1` would give a second one starting with `=`. */
export function csvCell(value: unknown): string {
  if (value === null || value === undefined) return '""';

  let text = value instanceof Date ? value.toISOString() : typeof value === 'object' ? jsonCell(value) : String(value);

  if (FORMULA_START.test(text)) text = `'${text}`;

  return `"${text.replace(/"/g, '""')}"`;
}

export function toCsv(rows: unknown[][], header: string[]): string {
  return [header, ...rows].map((row) => row.map(csvCell).join(',') + '\r\n').join('');
}

function abortError(signal: AbortSignal): unknown {
  return signal.reason instanceof Error && signal.reason.name === 'AbortError'
    ? signal.reason
    : new DOMException('The export was aborted.', 'AbortError');
}

function download(filename: string, content: string, type: string): void {
  const url = URL.createObjectURL(new Blob([content], { type }));
  const link = document.createElement('a');

  link.href = url;
  link.download = filename;
  link.style.display = 'none';
  document.body.appendChild(link);
  link.click();
  link.remove();

  setTimeout(() => URL.revokeObjectURL(url), 0);
}

/** Exports every page of the list's current filter and sort. The BOM tells spreadsheet apps the encoding. */
export async function exportCsv<M extends Model>(state: ResourceListState<M>, options: ExportCsvOptions<M>): Promise<ExportCsvResult> {
  const { maxRows = 5000, onProgress, signal } = options;
  const descriptor = state.definition.descriptor;
  const attributes = new Set((descriptor?.fields ?? []).filter((field) => !isRelation(field)).map((field) => field.name));

  const columns = options.columns
    .filter(([key, column]) => column.csv || attributes.has(key))
    .map(([key, column]) => ({
      header: extractText(column.name),
      value: column.csv ?? ((model: M) => model.attribute(key) as unknown),
    }));

  if (signal?.aborted) throw abortError(signal);

  const limit = descriptor?.pagination?.maxLimit ?? state.pageSize ?? PaginatedListState.DEFAULT_PAGE_SIZE;
  const { include, ...rest } = state.listParams();
  const params: ApiQueryParamsPlural = { ...rest };

  if (include !== undefined) params.include = Array.isArray(include) ? include.join(',') : include;
  const rows: unknown[][] = [];
  let truncated = false;
  let offset = 0;
  let total: number | null = null;

  while (true) {
    const results = await app.store.find<M[]>(state.type, { ...params, page: { offset, limit } });
    const payload = results.payload;
    const pageTotal = payload?.meta?.page?.total;

    if (typeof pageTotal === 'number') total = Math.min(pageTotal, maxRows);

    for (const model of results) {
      if (rows.length >= maxRows) {
        truncated = true;
        break;
      }

      rows.push(columns.map((column) => column.value(model)));
    }

    offset += limit;

    // `links.next` can be missing on a post-filtered page that came back short.
    const more = results.length > 0 && (!!payload?.links?.next || (total !== null ? offset < (pageTotal as number) : results.length === limit));

    if (more && rows.length >= maxRows) truncated = true;

    onProgress?.(rows.length, total);

    if (signal?.aborted) throw abortError(signal);

    if (!more || truncated) break;
  }

  download(
    `${state.type}-${dayjs().format('YYYY-MM-DD')}.csv`,
    '﻿' +
      toCsv(
        rows,
        columns.map((column) => column.header)
      ),
    'text/csv;charset=utf-8'
  );

  return { rows: rows.length, truncated };
}
