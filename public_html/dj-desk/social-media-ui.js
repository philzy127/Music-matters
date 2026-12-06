// Social content planner. Drafts sync through DJ Desk; publishing is always manual.
export function socialMediaUI({app,api,head,esc,message}) {
  let items=[];
  async function center(){
    app.innerHTML=head('PROMOTE THE MOMENTS','Social Media','Plan your Facebook and TikTok content, and keep track of what is ready to publish.')+`
      <section class="social-platforms">
        <div class="card"><span class="badge">FACEBOOK</span><h2>Reach local event planners</h2><p>Share wedding highlights, school dance announcements, testimonials, and availability updates.</p><a class="button secondary" href="https://www.facebook.com/" target="_blank" rel="noopener noreferrer">Open Facebook ↗</a></div>
        <div class="card"><span class="badge purple">TIKTOK</span><h2>Show the energy</h2><p>Plan short performance clips, DJ setup tours, lighting transformations, and dance-floor moments.</p><a class="button secondary" href="https://www.tiktok.com/" target="_blank" rel="noopener noreferrer">Open TikTok ↗</a></div>
      </section><section class="card social-planner"><p class="social-empty">Loading saved post ideas…</p></section>`;
    try{items=await api('admin/social-posts');render();}
    catch(error){app.querySelector('.social-planner').innerHTML=`<p class="social-empty">Could not load saved post ideas: ${esc(error.message)}</p>`;}
  }
  function render(){
    items.sort((a,b)=>(a.planned_date||'9999').localeCompare(b.planned_date||'9999'));
    app.innerHTML=head('PROMOTE THE MOMENTS','Social Media','Plan your Facebook and TikTok content, and keep track of what is ready to publish.')+`
      <section class="social-platforms">
        <div class="card"><span class="badge">FACEBOOK</span><h2>Reach local event planners</h2><p>Share wedding highlights, school dance announcements, testimonials, and availability updates.</p><a class="button secondary" href="https://www.facebook.com/" target="_blank" rel="noopener noreferrer">Open Facebook ↗</a></div>
        <div class="card"><span class="badge purple">TIKTOK</span><h2>Show the energy</h2><p>Plan short performance clips, DJ setup tours, lighting transformations, and dance-floor moments.</p><a class="button secondary" href="https://www.tiktok.com/" target="_blank" rel="noopener noreferrer">Open TikTok ↗</a></div>
      </section>
      <section class="card social-planner"><div class="social-section-head"><div><h2>Content planner</h2><p>Save ideas in DJ Desk for later review. After you publish on the platform yourself, mark the post as published here.</p></div><span class="badge">${items.length} posts</span></div>
        <form id="social-post-form" class="social-form">
          <label>Platform<select name="platform" required><option>Facebook</option><option>TikTok</option><option>Both</option></select></label>
          <label>Planned date<input name="date" type="date" required></label>
          <label>Post idea or title<input name="title" maxlength="120" required placeholder="e.g. Wedding dance floor highlight"></label>
          <label class="social-wide">Caption / script<textarea name="caption" rows="4" placeholder="Write your post or video script here..."></textarea></label>
          <label class="social-wide">Media notes<input name="media" placeholder="Which photo or video will you use?"></label>
          <div class="social-wide"><button type="submit" class="button">Save post idea</button></div>
        </form>
        <div class="social-post-list">${items.length?items.map(item=>`<article class="social-post" data-id="${esc(item.id)}"><div><div class="social-post-meta"><span class="badge ${item.platform==='TikTok'?'purple':''}">${esc(item.platform)}</span><span>${esc(item.planned_date||'No date')}</span><span class="badge">${Number(item.is_published)?'Published':'Draft'}</span></div><h3>${esc(item.title)}</h3>${item.caption?'<p>'+esc(item.caption)+'</p>':''}${item.media?'<small>Media: '+esc(item.media)+'</small>':''}</div><div class="social-post-actions"><button type="button" class="secondary" data-action="copy">Copy caption</button><button type="button" class="secondary" data-action="toggle">${Number(item.is_published)?'Mark draft':'Mark published'}</button><button type="button" class="secondary" data-action="delete">Delete</button></div></article>`).join(''):'<p class="social-empty">No post ideas yet. Add your first campaign above.</p>'}</div>
      </section><p class="social-note">Post ideas are saved to DJ Desk and available when you sign in on another device. Posts are never published automatically.</p>`;
    app.querySelector('#social-post-form').addEventListener('submit',async event=>{
      event.preventDefault();const fields=new FormData(event.currentTarget);
      const post={platform:fields.get('platform'),planned_date:fields.get('date'),title:String(fields.get('title')||'').trim(),caption:String(fields.get('caption')||'').trim(),media:String(fields.get('media')||'').trim()};
      if(!post.title||!post.planned_date)return;
      const submit=event.currentTarget.querySelector('[type="submit"]');submit.disabled=true;
      try{await api('admin/social-posts','POST',post);message('Post idea saved in DJ Desk.');await center();}
      catch(error){message('Could not save this post idea: '+error.message,true);submit.disabled=false;}
    });
    app.querySelectorAll('.social-post').forEach(row=>row.addEventListener('click',async event=>{
      const action=event.target.closest('button[data-action]')?.dataset.action;if(!action)return;
      const item=items.find(post=>post.id===row.dataset.id);if(!item)return;
      if(action==='copy'){try{await navigator.clipboard.writeText(item.caption||item.title);message('Caption copied.');}catch{message('Clipboard access unavailable. Select and copy the caption manually.',true);}return;}
      if(action==='delete'&&!confirm(`Delete “${item.title}”?`))return;
      try{
        if(action==='delete')await api('admin/social-posts/'+encodeURIComponent(item.id),'DELETE');
        else await api('admin/social-posts/'+encodeURIComponent(item.id),'PUT',{is_published:!Number(item.is_published)});
        message(action==='delete'?'Post idea deleted.':'Post status updated.');
        await center();
      }catch(error){message('Could not update this post idea: '+error.message,true);}
    }));
  }
  return {center};
}
