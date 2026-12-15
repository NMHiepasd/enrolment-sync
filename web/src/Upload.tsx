import { useRef, useState } from 'react'
import { BookOpen, Check, Clock3, Columns3, Download, FileSpreadsheet, ShieldCheck, UploadCloud, X } from 'lucide-react'

export function Header({ step }: { step: number }) {
  const guide = useRef<HTMLDialogElement>(null)
  return <>
    <header><div className="wrap bar">
      <div className="brand"><svg width="34" height="36" viewBox="0 0 34 36" aria-hidden="true">
        <path fill="#5046e5" d="M0 12 17 2l17 10-17 10z"/>
        <path fill="#908aff" d="m0 18 5-3 12 7 12-7 5 3-17 10z"/>
        <path fill="#5046e5" d="m0 24 5-3 12 7 12-7 5 3-17 10z"/>
      </svg>Enrolment Sync</div>
      <button className="plain" onClick={() => guide.current?.showModal()}><BookOpen/>CSV guide</button>
    </div></header>
    <dialog ref={guide} aria-label="CSV guide">
      <div className="bar"><h2>CSV guide</h2><button aria-label="Close" onClick={() => guide.current?.close()}><X/></button></div>
      <p>Use a comma-separated UTF-8 file with these nine column names in the first row. Column order can vary.</p>
      <dl>
        <dt>email, first_name, last_name</dt><dd>Include a valid email address and both names.</dd>
        <dt>course_code, role, status</dt><dd>Choose student, teacher or assistant. Status must be active or suspended.</dd>
        <dt>starts_at, ends_at, source_updated_at</dt><dd>Use Auckland local time, e.g. 2026-03-11T09:00:00, without a time zone suffix. The end must be on or after the start.</dd>
      </dl>
      <p>Each CSV record, including the header, can be up to 1 MiB. Extra columns such as notes
        are preserved in rejects. Each email and course pair should have just one role.</p>
      <Sample/>
    </dialog>
    <ol className="steps">{['Upload','Review','Result'].map((title, index) =>
      <li key={title} aria-current={step === index ? 'step' : undefined} className={step >= index ? 'active' : ''}>
        <span>{step > index ? <Check/> : index + 1}</span>{title}
      </li>)}</ol>
  </>
}

function Sample() {
  return <a download href="/enrolments_sample.csv"><Download/>Download sample CSV</a>
}

function Illustration() {
  return <svg className="illustration" aria-hidden="true" viewBox="0 0 220 130">
    <ellipse cx="111" cy="116" rx="66" ry="6" fill="#dedffd"/>
    <path d="M15 74q27 31 42 0c10-22-25-14-6 1s111 32 140-24" fill="none" stroke="#aca9ef" strokeDasharray="4 4" strokeWidth="2"/>
    <g transform="rotate(-13 95 72)">
      <rect x="62" y="22" width="74" height="87" rx="9" fill="#d1d1ff" stroke="#9996f5" strokeWidth="2"/>
      <path d="M74 37h36m-36 10h28" stroke="#9a98ed" strokeWidth="4" strokeLinecap="round"/>
    </g>
    <g transform="rotate(7 117 65)" strokeLinejoin="round">
      <path d="M88 10h42l24 24v68q0 8-8 8H88q-8 0-8-8V18q0-8 8-8Z" fill="white" stroke="#5550c9" strokeWidth="2.5"/>
      <path d="M130 10v18q0 6 6 6h18Z" fill="#c7c4ff" stroke="#5550c9" strokeWidth="2.5"/>
      <rect x="93" y="46" width="48" height="46" rx="4" fill="#edeefe"/>
      <path d="M93 58h48M93 70h48M93 81h48M108 46v46m17-46v46" stroke="#b2b1f5" strokeWidth="2"/>
      <rect x="92" y="45" width="50" height="12" rx="3" fill="#7169ed"/>
    </g>
    <rect x="126" y="78" width="55" height="32" rx="8" fill="#5046e5" stroke="white" strokeWidth="3"/>
    <text x="153" y="99" fontSize="15" fontWeight="800" textAnchor="middle" fill="white">CSV</text>
    <path fill="#ffb849" d="M179 16q1 12 12 13-11 1-12 13-2-12-12-13 10-1 12-13"/>
    <path fill="#817af4" d="M39 30q1 8 8 9-7 1-8 9-1-8-8-9 7-1 8-9"/>
    <circle cx="198" cy="73" r="3" fill="#ffb849"/>
  </svg>
}

export function Upload({ send, busy }: { send: (file: File) => void; busy: string }) {
  const input = useRef<HTMLInputElement>(null)
  const [over, setOver] = useState(false)
  return <>
    <div className="intro"><h1>Import enrolments</h1>
      <p>Upload your SIS export to review changes before applying them.</p></div>
    <section className="panel upload">
      <div className={'drop' + (over ? ' over' : '')}
        onDragOver={e => { e.preventDefault(); setOver(true) }}
        onDragLeave={() => setOver(false)}
        onDrop={e => {
          e.preventDefault()
          setOver(false)
          if (!busy && e.dataTransfer.files[0]) send(e.dataTransfer.files[0])
        }}>
        <Illustration/>
        <h2>{busy || 'Drop your CSV file here'}</h2>
        <p>{busy ? 'Keep this tab open while we check your file.' : 'or select a file from your computer'}</p>
        <input hidden type="file" accept=".csv,text/csv" ref={input} onChange={e => {
          const file = e.target.files?.[0]
          e.target.value = ''
          if (file) send(file)
        }}/>
        <button className="primary" disabled={!!busy} onClick={() => input.current?.click()}><UploadCloud/>Choose file</button>
        <small>CSV only · Up to 100 MB</small>
      </div>
      <aside>
        <h2>File requirements</h2>
        <div><FileSpreadsheet/><div><strong>CSV format</strong><p>Comma-separated, UTF-8 encoded.</p></div></div>
        <div><Columns3/><div><strong>9 required columns</strong><p>Include column names in the first row.</p></div></div>
        <div><Clock3/><div><strong>Auckland local time</strong><p>Use dates like 2026-03-11T09:00.</p></div></div>
        <Sample/>
      </aside>
    </section>
    <p className="note"><ShieldCheck/>No changes are saved until you apply the import.</p>
  </>
}
