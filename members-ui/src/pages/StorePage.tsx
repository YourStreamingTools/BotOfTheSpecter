import { useEffect, useRef, useState } from 'react'
import { buyStoreItem, fetchStore, loginUrl, type StoreData, type StoreItem } from '../api'
import { formatDateTime, STORE_TYPE_ICONS, STORE_TYPE_LABELS } from '../format'
import { Avatar, Empty, Loading } from '../ui'

export default function StorePage({ channel }: { channel: string }) {
  const [data, setData] = useState<StoreData | null>(null)
  const [failed, setFailed] = useState(false)
  const [note, setNote] = useState<{ text: string; ok: boolean } | null>(null)
  const [picked, setPicked] = useState<StoreItem | null>(null)
  const [buying, setBuying] = useState(false)
  const dialog = useRef<HTMLDialogElement>(null)

  const load = () => fetchStore(channel).then(setData)
  useEffect(() => { load().catch(() => setFailed(true)) }, [channel])
  useEffect(() => { if (data?.display_name) document.title = `${data.display_name} point store - BotOfTheSpecter Members` }, [data])
  useEffect(() => {
    if (!note) return
    const t = window.setTimeout(() => setNote(null), 6000)
    return () => window.clearTimeout(t)
  }, [note])
  useEffect(() => { if (picked) dialog.current?.showModal(); else dialog.current?.close() }, [picked])

  if (failed) return <div className="m-wrap"><Empty icon="fa-triangle-exclamation" title="This store did not load">Refresh the page to try again.</Empty></div>
  if (!data) return <div className="m-wrap"><Loading /></div>
  if (data.status === 'not_found' || data.status === 'invalid') return <div className="m-wrap"><Empty icon="fa-magnifying-glass" title="Channel not found">We couldn&rsquo;t find <strong>{channel}</strong> on BotOfTheSpecter. Check the spelling, or it may not have signed up yet.</Empty></div>
  if (data.status === 'unavailable') return <div className="m-wrap"><Empty icon="fa-store-slash" title="Store unavailable">This channel&rsquo;s store cannot be viewed.</Empty></div>

  const points = data.point_name || 'Points'
  const balance = data.balance || 0
  const items = data.items || []
  const waiting = !!data.settings?.stream_online_only && !data.stream_online
  const closed = !data.store_ready ? ['fa-store', 'No store yet', 'This channel has not set up a point store.']
    : !data.settings?.enabled ? ['fa-store-slash', 'The store is closed', 'The streamer has not turned their point store on.']
      : data.settings.paused ? ['fa-pause', 'The store is paused', 'Buying is paused for now. Check back soon.']
        : !items.length ? ['fa-box-open', 'Nothing for sale yet', 'The streamer has not added any items.'] : null

  async function buy() {
    if (!picked || buying) return
    setBuying(true)
    try {
      const r = await buyStoreItem(channel, picked.id, data!.csrf)
      setNote({ text: r?.message || (r?.success ? 'Bought.' : 'That did not go through.'), ok: !!r?.success })
      if (r?.success) await load().catch(() => undefined)
    } catch {
      setNote({ text: 'The store could not be reached. Check your points before trying again.', ok: false })
    }
    setBuying(false)
    setPicked(null)
  }

  function action(item: StoreItem) {
    if (item.stock !== null && item.stock <= 0) return <span className="m-off">Sold out</span>
    if (!data!.logged_in) return <a href={loginUrl()} className="m-btn m-btn-quiet">Log in to buy</a>
    if (waiting) return <span className="m-off">Live only</span>
    if (balance < item.cost) return <span className="m-off">{(item.cost - balance).toLocaleString()} short</span>
    return <button type="button" className="m-btn" onClick={() => setPicked(item)}>Buy<span className="m-sr"> {item.title}</span></button>
  }

  return (
    <div className="m-wrap">
      <a href={'/' + encodeURIComponent(channel)} className="m-back"><i className="fa-solid fa-chevron-left" aria-hidden="true" /> Back to {data.display_name}</a>
      <section className="m-card m-channel">
        <Avatar src={data.profile_image} name={data.display_name} size={64} />
        <div className="m-channel-name"><h1>{data.display_name} point store</h1><p>Spend the {points} you earn by watching and chatting.</p></div>
        {data.logged_in ? <div className="m-balance"><strong>{balance.toLocaleString()}</strong><span>Your {points}</span></div>
          : !closed && <a href={loginUrl()} className="m-btn">Log in to buy</a>}
      </section>
      <div className="m-live" aria-live="polite">{note && <p className={'m-note ' + (note.ok ? 'ok' : 'bad')}>{note.text}</p>}</div>
      {closed ? <Empty icon={closed[0]} title={closed[1]} back={false}>{closed[2]}</Empty> : <>
        {waiting && <p className="m-note warn">You can only buy while the stream is live.</p>}
        <div className="m-items">
          {items.map((item) => (
            <article key={item.id} className="m-card m-item">
              <div className="m-item-top"><i className={'fa-solid ' + (STORE_TYPE_ICONS[item.item_type] || 'fa-gift')} aria-hidden="true" />{item.stock !== null && item.stock > 0 && <span>{item.stock} left</span>}</div>
              <h2>{item.title}</h2>
              <p>{item.description || STORE_TYPE_LABELS[item.item_type] || ''}</p>
              <footer><strong>{item.cost.toLocaleString()} <span>{points}</span></strong>{action(item)}</footer>
            </article>
          ))}
        </div>
      </>}
      {!!data.recent?.length && (
        <section className="m-card m-panel">
          <h2>Your recent purchases</h2>
          <ul className="m-list">{data.recent.map((r, i) => <li key={i} className="m-bought"><strong>{r.item_title}</strong><span>{Number(r.cost).toLocaleString()} {points}</span><time>{formatDateTime(r.created_at)}</time></li>)}</ul>
        </section>
      )}
      <dialog ref={dialog} className="m-card m-dialog" onClose={() => setPicked(null)}>
        {picked && <>
          <h2>Buy {picked.title}?</h2>
          <p>It costs {picked.cost.toLocaleString()} {points}. You will have {(balance - picked.cost).toLocaleString()} left.</p>
          <div><button type="button" className="m-btn m-btn-quiet" disabled={buying} onClick={() => setPicked(null)}>Cancel</button><button type="button" className="m-btn" disabled={buying} onClick={buy}>{buying ? 'Buying...' : 'Buy'}</button></div>
        </>}
      </dialog>
    </div>
  )
}
