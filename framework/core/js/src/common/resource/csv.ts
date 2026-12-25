import app from '../app';
import type Mithril from 'mithril';
import type Model from '../Model';
import type { ApiQueryParamsPlural } from '../Store';
import extractText from '../utils/extractText';
import PaginatedListState from '../states/PaginatedListState';
import { isRelation } from './descriptor';
import type ResourceListState from './ResourceListState';

export interface ExportColumn<M extends Model = Model> {
  /** The header cell; reduced to its text. */
  name: Mithril.Children;
  /**
   * Default: the raw attribute when the column key is a descriptor field, relationships excluded. Any
   * other column without `csv` is left out.
   */
  csv?: (model: M) => string | number | null;
  /** Hidden columns are not exported. */
  hidden?: boolean;
}

export interface ExportCsvOptions<M extends Model = Model> {
  /** In display order, keyed as in the table's `ItemList`. */
  columns: [string, ExportColumn<M>][];
  /** Stop after this many rows. Default 5000. */
  maxRows?: number;
  /** Called after each page; `total` is capped at `maxRows`, null when unknown. */
  onProgress?: (rows: number, total: number | null) => void;
  /** Aborting rejects with an `AbortError` after the page being loaded; nothing is downloaded. */
  signal?: AbortSignal;
}

export interface ExportCsvResult {
  rows: number;
  /** More rows matched than `maxRows`. */
  truncated: boolean;
}

/**
 * What a spreadsheet reads as a formula: `= + - @`, also after whitespace, or a leading tab or carriage
 * return.
 */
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

/**
 * One CSV cell. Always quoted: a spreadsheet whose list separator is `;` would split an unquoted
 * `x;=1+1` into a second cell starting with `=`. Anything that starts like a formula gets a leading
 * `'`, a harmless `-5` included, which a spreadsheet then reads as text.
 */
export function csvCell(value: unknown): string {
  if (value === null || value === undefined) return '""';

  let text = value instanceof Date ? value.toISOString() : typeof value === 'object' ? jsonCell(value) : String(value);

  if (FORMULA_START.test(text)) text = `'${text}`;

  return `"${text.replace(/"/g, '""')}"`;
}

export function toCsv(rows: unknown[][], header: string[]): string {
  return [header, ...rows].map((row) => row.map(csvCell).join(',') + '\r\n').join('');
}

function today(): string {
  const now = new Date();

  return [now.getFullYear(), now.getMonth() + 1, now.getDate()].map((part) => String(part).padStart(2, '0')).join('-');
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

/**
 * Download a list's records, every page of its current filter and sort up to `maxRows`, as
 * `{type}-{YYYY-MM-DD}.csv`. The file starts with a UTF-8 BOM so spreadsheet apps detect the encoding.
 */
export async function exportCsv<M extends Model>(state: ResourceListState<M>, options: ExportCsvOptions<M>): Promise<ExportCsvResult> {
  const { maxRows = 5000, onProgress, signal } = options;
  const descriptor = state.definition.descriptor;
  const attributes = new Set((descriptor?.fields ?? []).filter((field) => !isRelation(field)).map((field) => field.name));

  const columns = options.columns
    .filter(([key, column]) => !column.hidden && (column.csv || attributes.has(key)))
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

    // `links.next` can be missing on a post-filtered page that came back short, so the total and
    // a full page count as "more" too.
    const more = results.length > 0 && (!!payload?.links?.next || (total !== null ? offset < (pageTotal as number) : results.length === limit));

    if (more && rows.length >= maxRows) truncated = true;

    onProgress?.(rows.length, total);

    if (signal?.aborted) throw abortError(signal);

    if (!more || truncated) break;
  }

  download(
    `${state.type}-${today()}.csv`,
    '﻿' +
      toCsv(
        rows,
        columns.map((column) => column.header)
      ),
    'text/csv;charset=utf-8'
  );

  return { rows: rows.length, truncated };
}
