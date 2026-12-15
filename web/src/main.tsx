import { useRef, useState } from 'react'
import { createRoot } from 'react-dom/client'
import { ArrowRight, CheckCircle2, ChevronLeft, ChevronRight, Download, FileText, RefreshCw, AlertCircle, X, Plus } from 'lucide-react'
import { actions, ApiError, change, initial, read, reasons, upload, type Page, type Filters, type Row } from './api'
import { Header, Upload } from './Upload'
import '@fontsource-variable/inter'
import './style.css'

const fmt = (n: number) => n.toLocaleString('en-NZ')
const label = (s: string) => s.replaceAll('_', ' ').replace(/^./, c => c.toUpperCase())
const why = (row: Row) => row.detail || ({
  create: 'New enrolment', update: 'Stored values will change', unchanged: 'Matches stored values',
  skip: 'Skipped', conflict: 'Conflicting roles',
})[row.action]

function Rows({ data }: { data: Page }) {
  const dialog = useRef<HTMLDialogElement>(null)
  const [row, select] = useState<Row>()
  return <>
    <div className="scroll"><table>
      <thead><tr>{['Line','Enrolment','Course','Role','Action','Reason',''].map(title =>
        <th key={title}>{title}</th>)}</tr></thead>
      <tbody>{data.rows.map(r => <tr key={r.line}>
        <td>{r.line}</td>
        <td><strong>{r.normalized.first_name} {r.normalized.last_name}</strong><small>{r.normalized.email || 'Missing email'}</small></td>
        <td>{r.normalized.course_code || '—'}</td><td>{r.normalized.role || '—'}</td>
        <td><span className={'badge ' + r.action}>{label(r.action)}</span></td>
        <td>{r.reason === 'ok' ? why(r) : label(r.reason)}</td>
        <td><button className="plain" aria-label={'Details for line ' + r.line}
          onClick={() => { select(r); dialog.current?.showModal() }}>Details<ChevronRight/></button></td>
      </tr>)}</tbody>
    </table></div>
    {!data.rows.length && <p className="empty">No rows match this selection.</p>}
    <dialog className="row-details" aria-label="Row details" ref={dialog}>
      <div className="bar"><h2>Line {row?.line} · {label(row?.action || '')}</h2>
        <button aria-label="Close" onClick={() => dialog.current?.close()}><X/></button></div>
      {row && <div className="detail-body" key={row.line}>
        <p>{why(row)}</p>
        <small>Incoming timestamps ending in Z are UTC after conversion.
          Rejected rows may still show original input in Auckland local time.</small>
        <div className="scroll"><table><thead><tr><th>Field</th><th>Stored</th><th>Incoming</th></tr></thead>
          <tbody>{Object.entries(row.normalized).map(([key, value]) =>
            <tr key={key}><td>{key}</td><td>{row.before?.[key] || '—'}</td><td>{value || '—'}</td></tr>)}</tbody>
        </table></div>
        <details><summary>Original CSV fields</summary>
          {data.header.map((h,i) => <p key={i}><strong>{h}</strong> {row.raw[i]}</p>)}
        </details>
      </div>}
    </dialog>
  </>
}

type View = { data: Page; filters: Filters; name: string; done: boolean }
function App() {
  const [view, setView] = useState<View>()
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')
  const [blocked, block] = useState<'stale' | 'expired' | 'retry' | ''>('')
  const confirm = useRef<HTMLDialogElement>(null)

  async function run(title: string, task: () => Promise<void>, applying = false) {
    if (busy) return
    setBusy(title)
    setError('')
    try { await task() }
    catch (err) {
      const status = err instanceof ApiError ? err.status : 0
      if (status === 410 || status === 404) block('expired')
      else if (applying) block(status === 503 ? 'retry' : 'stale')
      setError(status === 410 || status === 404 ? 'Preview unavailable. Start a new import.' :
        applying && ![409,503].includes(status) ? 'Could not confirm the result. Refresh before applying again.' :
        err instanceof ApiError ? err.message : 'Connection failed. Check the server and try again.')
    } finally { setBusy('') }
  }

  async function show(id: string, name: string) {
    const data = await read(id, initial)
    setView({ data, filters: initial, name, done: false })
    block('')
    window.scrollTo(0,0)
  }

  function send(file: File) {
    if (!file.name.toLowerCase().endsWith('.csv')) return setError('Choose a CSV file.')
    if (file.size > 100 * 1024 * 1024) return setError('This file exceeds the 100 MB limit.')
    void run('Preparing preview…', async () => show((await upload(file)).preview_id, file.name))
  }

  const notice = error && <div role="alert"><AlertCircle/>{error}</div>
  if (!view) return <><Header step={0}/><main className="wrap">{notice}<Upload send={send} busy={busy}/></main></>

  const { data, filters, name, done } = view
  const { preview_id: id, summary: counts, page, matched, page_size: size } = data
  const changes = counts.create + counts.update
  const expired = blocked === 'expired'

  function filter(patch: Partial<Filters>) {
    const next = { ...filters, page: 1, ...patch }
    void run('Loading rows…', async () => {
      const data = await read(id, next)
      setView({ data, filters: next, name, done })
      if (patch.page && patch.page !== filters.page) {
        document.querySelector('.filters')?.scrollIntoView()
      }
    })
  }

  function apply() {
    confirm.current?.close()
    void run('Applying import…', async () => {
      const result = await change(id, 'apply')
      if (result.preview_id !== id) throw new Error()
      setView({ data: { ...data, ...result }, filters, name, done: true })
      block('')
      window.scrollTo(0,0)
    }, true)
  }

  return <><Header step={done ? 2 : 1}/>
    <main className="wide wrap" aria-busy={!!busy}>
      <div className="bar heading">
        <div><h1>{done ? 'Import complete' : 'Review enrolments'}</h1>
          <p className="filename"><FileText/>{name} · {fmt(data.total)} rows</p></div>
        <div className="tools">
          <button disabled={!!busy} onClick={() => { setView(undefined); block(''); setError('') }}>
            <Plus/>New import</button>
          {!done && !expired && <>
            <button disabled={!!busy} onClick={() => run('Refreshing preview…', async () =>
              show((await change(id, 'refresh')).preview_id, name))}><RefreshCw/>Refresh</button>
            <button className="primary" disabled={!!busy || blocked === 'stale' || !changes}
              onClick={() => confirm.current?.showModal()}>
              {blocked === 'retry' ? 'Retry apply' : 'Apply changes'}<ArrowRight/>
            </button>
          </>}
        </div>
      </div>
      {notice}
      {done && <div className="success" role="status"><CheckCircle2/>
        {fmt(counts.create)} created and {fmt(counts.update)} updated. Skips and conflicts were left out.</div>}
      {!done && !changes && <p>No changes to apply. Check any skipped or conflicting rows.</p>}
      <div className="metrics">{actions.map(a =>
        <button key={a} disabled={!!busy || expired} aria-pressed={filters.action === a}
          onClick={() => filter({ action: filters.action === a ? '' : a })}>
          <span><i className={a}/>{label(a)}</span><b>{fmt(counts[a])}</b>
        </button>)}</div>
      <section className="panel">
        <div className="bar filters"><div className="tools">
          <button disabled={!!busy || expired} aria-pressed={!filters.action && !filters.reason}
            onClick={() => filter(initial)}>All rows</button>
          <select aria-label="Reason" disabled={!!busy || expired} value={filters.reason}
            onChange={e => filter({reason: e.target.value})}>
            <option value="">All reasons</option>{reasons.map(r => <option key={r} value={r}>{label(r)}</option>)}
          </select>
          <small role="status">{busy || fmt(matched) + ' rows'}</small>
        </div>
        {!expired && counts.skip + counts.conflict > 0 &&
          <a download href={'/api/previews/' + id + '/rejects.csv'}><Download/>Download rejects ({fmt(counts.skip + counts.conflict)})</a>}
        </div>
        <Rows key={id + ':' + page} data={data}/>
        <div className="bar pagination">
          <small>{matched ? fmt((page-1)*size+1) : 0}–{fmt(Math.min(page*size, matched))} of {fmt(matched)}</small>
          <div className="tools">
            <button disabled={!!busy || expired || page === 1} onClick={() => filter({page:page-1})}><ChevronLeft/>Previous</button>
            <button disabled={!!busy || expired || page*size >= matched} onClick={() => filter({page:page+1})}>Next<ChevronRight/></button>
          </div>
        </div>
      </section>
      <p className="note">Preview expires at {new Date(data.expires_at).toLocaleTimeString()} local time.</p>
      <dialog ref={confirm} aria-label="Confirm import">
        <h2>Apply {fmt(changes)} changes?</h2>
        <p>This imports the full file, including rows outside the current filters.</p>
        <p>{fmt(counts.create)} enrolments will be created and {fmt(counts.update)} updated.</p>
        <div className="tools"><button onClick={() => confirm.current?.close()}>Cancel</button>
          <button className="primary" onClick={apply}>Confirm apply</button></div>
      </dialog>
    </main></>
}

createRoot(document.getElementById('root')!).render(<App/>)
