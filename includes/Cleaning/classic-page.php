<?php
/**
 * La pagina "Calendario Pulizie" di sempre, uguale al vecchio plugin di Casa Volterra (stesso aspetto e stessi testi).
 * Caricata da CVM\Cleaning\Classic, che le passa le prenotazioni di Casa Volterra Manager.
 * phpcs:ignoreFile -- Codice portato com'era: chi pulisce non deve accorgersi del cambio.
 */

defined( 'ABSPATH' ) || exit;

function cvm_pul_name(array $b): string {
    // Campo principale dell'API Smoobu v1: 'guest-name' (con trattino)
    $full = trim($b['guest-name'] ?? '');
    if ($full) return $full;
    // Campi alternativi (alcune versioni/canali)
    $f = trim($b['guestFirstName'] ?? $b['firstname'] ?? $b['first_name'] ?? $b['firstName'] ?? '');
    $l = trim($b['guestLastName']  ?? $b['lastname']  ?? $b['last_name']  ?? $b['lastName']  ?? '');
    if (!$f && !$l && isset($b['guest']) && is_array($b['guest'])) {
        $g = $b['guest'];
        $f = trim($g['firstName'] ?? $g['firstname'] ?? $g['name'] ?? '');
        $l = trim($g['lastName']  ?? $g['lastname']  ?? '');
    }
    if (!$f && !$l) {
        $full2 = trim($b['guestName'] ?? $b['name'] ?? '');
        if ($full2) return $full2;
    }
    $n = trim("$f $l");
    return $n !== '' ? $n : '';
}
function cvm_pul_short(array $b, int $max=9): string {
    $full = cvm_pul_name($b);
    if (!$full) return '—';
    $parts = explode(' ', $full);
    // Mostra cognome (ultima parola) se c'è più di una parola
    $show = count($parts) > 1 ? end($parts) : $parts[0];
    return mb_substr(ucfirst(mb_strtolower(trim($show))), 0, $max);
}
function cvm_pul_pax(array $b): string {
    $a=(int)($b['adults']??0); $c=(int)($b['children']??0); $p=[];
    if ($a>0) $p[]=$a.' adult'.($a>1?'i':'o');
    if ($c>0) $p[]=$c.' bambin'.($c>1?'i':'o');
    return implode(' + ', $p);
}
function cvm_pul_tot_pax(array $b): int {
    return (int)($b['adults']??0) + (int)($b['children']??0);
}
function cvm_pul_fmt_date(string $d): string {
    if (!$d) return '—';
    static $dy=['Dom','Lun','Mar','Mer','Gio','Ven','Sab'];
    static $mo=['','Gen','Feb','Mar','Apr','Mag','Giu','Lug','Ago','Set','Ott','Nov','Dic'];
    $ts=strtotime($d);
    return $dy[(int)date('w',$ts)].' '.date('d',$ts).' '.$mo[(int)date('n',$ts)];
}
function cvm_pul_month_it(string $mk): string {
    static $m=['01'=>'Gennaio','02'=>'Febbraio','03'=>'Marzo','04'=>'Aprile','05'=>'Maggio',
               '06'=>'Giugno','07'=>'Luglio','08'=>'Agosto','09'=>'Settembre',
               '10'=>'Ottobre','11'=>'Novembre','12'=>'Dicembre'];
    [$y,$n]=explode('-',$mk); return ($m[$n]??$n).' '.$y;
}
function cvm_pul_ota_badge(string $ch): string {
    if (!$ch) return '';
    $cl=strtolower($ch);
    if ((strpos($cl,'airbnb') !== false))      return "<span class='ota ota-ab'>Airbnb</span>";
    if ((strpos($cl,'booking') !== false))     return "<span class='ota ota-bk'>Booking.com</span>";
    if ((strpos($cl,'vrbo') !== false)||(strpos($cl,'homeaway') !== false)) return "<span class='ota ota-vb'>VRBO</span>";
    if ((strpos($cl,'expedia') !== false))     return "<span class='ota ota-ex'>Expedia</span>";
    if ((strpos($cl,'tripadvisor') !== false)) return "<span class='ota ota-ta'>TripAdvisor</span>";
    if ((strpos($cl,'agoda') !== false))       return "<span class='ota ota-ag'>Agoda</span>";
    if ((strpos($cl,'google') !== false))      return "<span class='ota ota-go'>Google</span>";
    if ((strpos($cl,'direct') !== false)||(strpos($cl,'diretto') !== false)||(strpos($cl,'smoobu') !== false))
        return "<span class='ota ota-di'>Diretto</span>";
    return "<span class='ota ota-xx'>".esc_html($ch)."</span>";
}
function cvm_pul_ota_class(string $ch): string {
    $cl=strtolower($ch);
    if ((strpos($cl,'airbnb') !== false))  return 'ob-ab';
    if ((strpos($cl,'booking') !== false)) return 'ob-bk';
    if ((strpos($cl,'vrbo') !== false)||(strpos($cl,'homeaway') !== false)) return 'ob-vb';
    if ((strpos($cl,'expedia') !== false)) return 'ob-ex';
    if ((strpos($cl,'trip') !== false))    return 'ob-ta';
    if ((strpos($cl,'agoda') !== false))   return 'ob-ag';
    return 'ob-di';
}

/* ── CARD HTML ── */
function cvm_pul_card(array $b, string $today, string $tomorrow): string {
    $arr=$b['arrival']??''; $dep=$b['departure']??'';
    $name=cvm_pul_name($b)?:'(nome non disp.)';
    $nights=(int)($b['nights']??0);
    $ch=$b['channel']['name']??'';
    $notes=trim($b['guestNotes']??'');
    $ci_t=$b['check-in']??$b['checkIn']??''; $co_t=$b['check-out']??$b['checkOut']??'';
    $pax=cvm_pul_pax($b);
    if      ($arr===$today)    {$cc='c-ci';  $badge='✅ Check-in OGGI';  $bc='b-green';}
    elseif  ($dep===$today)    {$cc='c-co';  $badge='🧹 Check-out OGGI';$bc='b-orange';}
    elseif  ($arr===$tomorrow) {$cc='c-tom'; $badge='📅 Domani';         $bc='b-blue';}
    elseif  ($arr<$today)      {$cc='c-old'; $badge=''; $bc='';}
    else                        {$cc='c-fut'; $badge=''; $bc='';}
    ob_start(); ?>
    <div class="cvcal-card <?php echo $cc;?>">
      <div class="cc-top">
        <div class="cc-guest"><?php echo esc_html($name);?></div>
        <?php if($badge):?><div class="cc-badge <?php echo $bc;?>"><?php echo $badge;?></div><?php endif;?>
      </div>
      <?php if($nights>0):?><div class="cc-nights">🌙 <?php echo $nights;?> notte<?php echo $nights!==1?'i':'';?></div><?php endif;?>
      <div class="cc-dates">
        <div class="cc-dbox">
          <div class="cc-dlbl">📥 Check-in</div>
          <div class="cc-dval"><?php echo esc_html(cvm_pul_fmt_date($arr));?></div>
          <?php if($ci_t):?><div class="cc-dtime">⏰ <?php echo esc_html($ci_t);?></div><?php endif;?>
        </div>
        <div class="cc-dbox">
          <div class="cc-dlbl">📤 Check-out</div>
          <div class="cc-dval"><?php echo esc_html(cvm_pul_fmt_date($dep));?></div>
          <?php if($co_t):?><div class="cc-dtime">⏰ <?php echo esc_html($co_t);?></div><?php endif;?>
        </div>
      </div>
      <div class="cc-meta">
        <?php if($pax):?><span class="cc-pill">👥 <?php echo esc_html($pax);?></span><?php endif;?>
        <?php echo cvm_pul_ota_badge($ch);?>
      </div>
      <?php if($notes):?><div class="cc-notes">💬 <?php echo esc_html($notes);?></div><?php endif;?>
    </div>
    <?php return ob_get_clean();
}

/* ── MAIN RENDER ── */
function cvm_pul_render(string $base_url): void {
    if (!is_user_logged_in() || !\CVM\Cleaning\Module::can()) {
        echo '<div class="cvcal-login"><p>🔒 Accesso riservato al personale autorizzato.</p></div>';
        return;
    }
    $bk = \CVM\Cleaning\Classic::bookings();
    $today    = \CVM\Util::today();
    $tomorrow = \CVM\Util::add_days($today, 1);
    $view = sanitize_text_field($_GET['view'] ?? 'calendar');
    $cm   = sanitize_text_field($_GET['month'] ?? substr($today,0,7));
    if (!preg_match('/^\d{4}-\d{2}$/',$cm)) $cm = substr($today,0,7);
    $pm = date('Y-m', strtotime($cm.'-01 -1 month'));
    $nm = date('Y-m', strtotime($cm.'-01 +1 month'));

    // Categorize
    $ci_t=$co_t=$up=$past=[];
    if (!is_wp_error($bk)) {
        foreach ($bk as $b) {
            $a=$b['arrival']??''; $d=$b['departure']??'';
            if      ($a===$today) $ci_t[]=$b;
            elseif  ($d===$today) $co_t[]=$b;
            elseif  ($a>$today)   $up[]=$b;
            else                  $past[]=$b;
        }
        usort($up, fn($a,$b)=>strcmp($a['arrival']??'',$b['arrival']??''));
    }
    $tot_f=count($ci_t)+count($co_t)+count($up);
    $tot_p=count($past);
    $tot_a=is_wp_error($bk)?0:count($bk);

    // Build day_map (CI/CO events per day) and stay_map (occupied intermediate days)
    $day_map=[]; $stay_map=[];
    if (!is_wp_error($bk)) {
        foreach ($bk as $b) {
            $a=$b['arrival']??''; $d=$b['departure']??'';
            if ($a) $day_map[$a][]=['t'=>'ci','b'=>$b];
            if ($d) $day_map[$d][]=['t'=>'co','b'=>$b];
            if ($a && $d) {
                $ts_a=strtotime($a); $ts_d=strtotime($d);
                for ($ts=$ts_a+86400; $ts<$ts_d; $ts+=86400)
                    $stay_map[date('Y-m-d',$ts)]=true;
            }
        }
    }

    // Stats
    $s_dom=0; $s_wk=0; $we=\CVM\Util::add_days($today, 7);
    foreach ($up as $b) { $a=$b['arrival']??'';
        if ($a===$tomorrow) $s_dom++;
        if ($a>=$today&&$a<=$we) $s_wk++;
    }

    // List filter
    $lf = sanitize_text_field($_GET['lf'] ?? 'upcoming');
    if ($lf === 'past')     $show_list = $past;
    elseif ($lf === 'all')  $show_list = array_merge(array_merge($ci_t,$co_t,$up),$past);
    else                    $show_list = array_merge($ci_t,$co_t,$up);

    $burl = function($args) use ($base_url) { return add_query_arg($args, $base_url); };

    // Pass full JSON to JS
    $bk_json = json_encode(is_wp_error($bk)?[]:$bk, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE);
    ?>
<div id="cvcal-wrap">

<!-- HEADER -->
<div class="cvcal-hdr">
  <div><div class="ch-t">🏠 Calendario Pulizie</div><div class="ch-s">Casa Volterra · <?php echo wp_date('d/m/Y');?></div></div>
  <div class="ch-act">
    <?php if(!is_wp_error($bk)):?><button id="cvcal-copy-btn" class="ch-btn ch-green" onclick="cvcalCopy()">📋 Copia mese</button><?php endif;?>
    <?php if(current_user_can(\CVM\Installer::CAP_MANAGE)):?><a href="<?php echo esc_url(admin_url('admin.php?page=cvm-cleaning'));?>" class="ch-btn">⚙️</a><?php endif;?>
  </div>
</div>

<?php if(is_wp_error($bk)):?>
<div class="cvcal-err"><span>⚠️</span><div><b>Errore caricamento</b><br><?php echo esc_html($bk->get_error_message());?></div></div>
<?php else:?>

<!-- STATS -->
<div class="cvcal-stats">
  <div class="cs cs-g"><div class="csn"><?php echo count($ci_t);?></div><div class="csl">CI Oggi</div></div>
  <div class="cs cs-o"><div class="csn"><?php echo count($co_t);?></div><div class="csl">CO Oggi</div></div>
  <div class="cs cs-b"><div class="csn"><?php echo $s_dom;?></div><div class="csl">CI Dom.</div></div>
  <div class="cs"><div class="csn"><?php echo $s_wk;?></div><div class="csl">CI Sett.</div></div>
  <div class="cs cs-p"><div class="csn"><?php echo $tot_f;?></div><div class="csl">Future</div></div>
</div>

<!-- VIEW TABS -->
<div class="cvcal-vbar">
  <a href="<?php echo esc_url($burl(['view'=>'calendar','month'=>$cm]));?>" class="vt <?php echo $view==='calendar'?'vt-on':'';?>">📅 Calendario</a>
  <a href="<?php echo esc_url($burl(['view'=>'list','month'=>$cm]));?>" class="vt <?php echo $view==='list'?'vt-on':'';?>">☰ Lista</a>
</div>

<?php if($view==='calendar'):?>
<!-- ═══ CALENDAR ═══ -->
<div class="cal-nav">
  <a href="<?php echo esc_url($burl(['view'=>'calendar','month'=>$pm]));?>" class="cal-navbtn">‹</a>
  <div class="cal-mtitle"><?php echo esc_html(cvm_pul_month_it($cm));?></div>
  <a href="<?php echo esc_url($burl(['view'=>'calendar','month'=>$nm]));?>" class="cal-navbtn">›</a>
</div>

<div class="cal-grid">
  <?php foreach(['L','M','M','G','V','S','D'] as $h) echo '<div class="cal-dh">'.$h.'</div>';?>
  <?php
  $ft=strtotime($cm.'-01'); $dt=(int)date('t',$ft); $fd=(int)date('N',$ft);
  for($i=1;$i<$fd;$i++) echo '<div class="cal-e"></div>';
  for($d=1;$d<=$dt;$d++){
    $ds=$cm.'-'.str_pad($d,2,'0',STR_PAD_LEFT);
    $evs=$day_map[$ds]??[];
    $is_stay=isset($stay_map[$ds]);
    $hci=$hco=false;
    foreach($evs as $e){if($e['t']==='ci')$hci=true;if($e['t']==='co')$hco=true;}
    $cls='cal-c';
    if($ds===$today) $cls.=' cal-td';
    if    ($hci&&$hco) $cls.=' cal-turn';
    elseif($hci)       $cls.=' cal-ci';
    elseif($hco)       $cls.=' cal-co';
    elseif($is_stay)   $cls.=' cal-stay';
    if(!empty($evs)) $cls.=' cal-ev';
    $onclick=!empty($evs)?sprintf(' onclick="cvcalDay(\'%s\')"',esc_js($ds)):'';
    echo '<div class="'.$cls.'"'.$onclick.'>';
    echo '<div class="cal-n">'.$d.'</div>';
    // Info ospite nella cella
    if(!empty($evs)){
      foreach($evs as $e){
        $eb=$e['b']; $et=$e['t'];
        $sn=cvm_pul_short($eb,8);
        $tp=cvm_pul_tot_pax($eb);
        $oc=cvm_pul_ota_class($eb['channel']['name']??'');
        echo '<div class="cel cel-'.$et.'">';
        echo '<div class="cel-bar '.$oc.'"></div>';
        echo '<div class="cel-lbl">'.($et==='ci'?'Arrivo':'Partenza').'</div>';
        echo '<div class="cel-nm">'.esc_html($sn).'</div>';
        if($tp>0) echo '<div class="cel-px">👤'.$tp.'</div>';
        echo '</div>';
      }
    } elseif($is_stay){
      foreach((!is_wp_error($bk)?$bk:[]) as $sb){
        if(strtotime($ds)>strtotime($sb['arrival']??'')&&strtotime($ds)<strtotime($sb['departure']??'')){
          echo '<div class="cel-sty">'.esc_html(cvm_pul_short($sb,8)).'</div>';
          break;
        }
      }
    }
    echo '</div>';
  }
  $ld=(int)date('N',strtotime($cm.'-'.$dt));
  for($i=$ld;$i<7;$i++) echo '<div class="cal-e"></div>';
  ?>
</div>

<div class="cal-leg">
  <span class="lb lb-free"></span>Libero&nbsp;&nbsp;
  <span class="lb lb-occ"></span>Occupato&nbsp;&nbsp;
  <span class="lb lb-co"></span>Check-out&nbsp;&nbsp;
  <span class="lb lb-turn"></span>Cambio ospite
</div>

<!-- PANNELLO GIORNO (sempre presente nel DOM) -->
<div id="cvcal-panel" style="display:none">
  <div class="panel-hdr">
    <div id="panel-title" class="panel-ttl"></div>
    <button class="panel-x" onclick="cvcalClose()">✕</button>
  </div>
  <div id="panel-body" class="panel-bd"></div>
</div>

<?php else:?>
<!-- ═══ LIST ═══ -->
<div class="lst-tabs">
  <?php $lb=add_query_arg(['view'=>'list','month'=>$cm],$base_url).'&lf=';?>
  <a href="<?php echo esc_url($lb.'upcoming');?>" class="lt <?php echo $lf==='upcoming'?'lt-on':'';?>">📅 Arrivi <span class="ltc"><?php echo $tot_f;?></span></a>
  <a href="<?php echo esc_url($lb.'past');?>" class="lt <?php echo $lf==='past'?'lt-on':'';?>">✓ Passate <span class="ltc"><?php echo $tot_p;?></span></a>
  <a href="<?php echo esc_url($lb.'all');?>" class="lt <?php echo $lf==='all'?'lt-on':'';?>">📋 Tutte <span class="ltc"><?php echo $tot_a;?></span></a>
</div>
<div class="lst-body">
  <?php if(empty($show_list)):?>
    <div class="cvcal-empty"><span>📭</span><p>Nessuna prenotazione</p></div>
  <?php else:
    $gr=[];
    foreach($show_list as $b){ $mk=substr($b['arrival']??$today,0,7); $gr[$mk][]=$b; }
    foreach($gr as $mk=>$ml): $n=count($ml);?>
    <div class="lst-mgrp">
      <div class="lst-mhdr"><?php echo esc_html(cvm_pul_month_it($mk));?><span class="lst-mcnt"><?php echo $n;?> prenotazion<?php echo $n===1?'e':'i';?></span></div>
      <?php foreach($ml as $b) echo cvm_pul_card($b,$today,$tomorrow);?>
    </div>
    <?php endforeach; endif;?>
</div>
<?php endif;?>

<!-- JS DATA + FUNCTIONS -->
<script>
const BK = <?php echo $bk_json;?>;
const CM = '<?php echo esc_js($cm);?>';
const DY = ['Dom','Lun','Mar','Mer','Gio','Ven','Sab'];
const MS = ['','Gen','Feb','Mar','Apr','Mag','Giu','Lug','Ago','Set','Ott','Nov','Dic'];
const MF = ['','Gennaio','Febbraio','Marzo','Aprile','Maggio','Giugno','Luglio','Agosto','Settembre','Ottobre','Novembre','Dicembre'];

function xn(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function fd(s){ if(!s) return '—'; const d=new Date(s+'T00:00:00'); return DY[d.getDay()]+' '+String(d.getDate()).padStart(2,'0')+' '+MS[d.getMonth()+1]; }

// Risolve il nome ospite da tutti i possibili campi Smoobu
function gn(b){
  let f=(b.guestFirstName||b.firstname||b.first_name||b.firstName||'').trim();
  let l=(b.guestLastName ||b.lastname ||b.last_name ||b.lastName ||'').trim();
  if(!f&&!l&&b.guest){ f=(b.guest.firstName||b.guest.firstname||b.guest.name||'').trim(); l=(b.guest.lastName||b.guest.lastname||'').trim(); }
  if(!f&&!l){ const v=(b.guestName||b.name||'').trim(); if(v){const p=v.split(' ');f=p[0];l=p.slice(1).join(' ');} }
  return (l||f||'').trim()||null;
}
function pax(b){ const a=parseInt(b.adults)||0,c=parseInt(b.children)||0,p=[];
  if(a>0)p.push(a+(a===1?' adulto':' adulti')); if(c>0)p.push(c+(c===1?' bambino':' bambini')); return p.join(' + '); }
function tot(b){ return (parseInt(b.adults)||0)+(parseInt(b.children)||0); }

function otaBadge(ch){
  if(!ch) return '';
  const c=ch.toLowerCase();
  if(c.includes('airbnb'))       return `<span class='ota ota-ab'>Airbnb</span>`;
  if(c.includes('booking'))      return `<span class='ota ota-bk'>Booking.com</span>`;
  if(c.includes('vrbo')||c.includes('homeaway')) return `<span class='ota ota-vb'>VRBO</span>`;
  if(c.includes('expedia'))      return `<span class='ota ota-ex'>Expedia</span>`;
  if(c.includes('tripadvisor'))  return `<span class='ota ota-ta'>TripAdvisor</span>`;
  if(c.includes('agoda'))        return `<span class='ota ota-ag'>Agoda</span>`;
  if(c.includes('google'))       return `<span class='ota ota-go'>Google</span>`;
  if(c.includes('direct')||c.includes('diretto')||c.includes('smoobu')) return `<span class='ota ota-di'>Diretto</span>`;
  return `<span class='ota ota-xx'>${xn(ch)}</span>`;
}

// ── TAP SUL GIORNO → PANNELLO DETTAGLIO ──
function cvcalDay(dateStr){
  const entries=[];
  BK.forEach(b=>{ if(b.arrival===dateStr) entries.push({t:'ci',b}); if(b.departure===dateStr) entries.push({t:'co',b}); });
  if(!entries.length) return;

  const d=new Date(dateStr+'T00:00:00');
  document.getElementById('panel-title').textContent='📅 '+DY[d.getDay()]+' '+d.getDate()+' '+MF[d.getMonth()+1];

  let html='';
  entries.forEach(({t,b})=>{
    const isCi=t==='ci';
    const name=gn(b)||'(nome non disponibile)';
    const badge=isCi?'✅ Check-in':'🧹 Check-out';
    const bc=isCi?'b-green':'b-orange';
    const cc=isCi?'c-ci':'c-co';
    const nights=parseInt(b.nights)||0;
    const p=pax(b); const ch=b.channel?.name||''; const ota=otaBadge(ch);
    const notes=b.guestNotes||'';
    const ciTime=b.checkIn||''; const coTime=b.checkOut||'';
    html+=`<div class="cvcal-card ${cc}">
      <div class="cc-top"><div class="cc-guest">${xn(name)}</div><div class="cc-badge ${bc}">${badge}</div></div>
      ${nights?`<div class="cc-nights">🌙 ${nights} notte${nights===1?'':'i'}</div>`:''}
      <div class="cc-dates">
        <div class="cc-dbox"><div class="cc-dlbl">📥 Check-in</div><div class="cc-dval">${fd(b.arrival)}</div>${ciTime?`<div class="cc-dtime">⏰ ${xn(ciTime)}</div>`:''}</div>
        <div class="cc-dbox"><div class="cc-dlbl">📤 Check-out</div><div class="cc-dval">${fd(b.departure)}</div>${coTime?`<div class="cc-dtime">⏰ ${xn(coTime)}</div>`:''}</div>
      </div>
      <div class="cc-meta">${p?`<span class="cc-pill">👥 ${xn(p)}</span>`:''}${ota}</div>
      ${notes?`<div class="cc-notes">💬 ${xn(notes)}</div>`:''}
    </div>`;
  });

  document.getElementById('panel-body').innerHTML=html;
  const panel=document.getElementById('cvcal-panel');
  panel.style.display='block';
  setTimeout(()=>panel.scrollIntoView({behavior:'smooth',block:'start'}),80);
}
function cvcalClose(){ document.getElementById('cvcal-panel').style.display='none'; }

// ── COPIA MESE ──
function cvcalCopy(){
  const [y,m]=CM.split('-').map(Number);
  const mName=MF[m]+' '+y;

  // Una riga per prenotazione, filtra quelle con CI o CO nel mese
  const list=[];
  BK.forEach(b=>{
    const arrM=(b.arrival||'').slice(0,7);
    const depM=(b.departure||'').slice(0,7);
    if(arrM===CM||depM===CM) list.push(b);
  });
  list.sort((a,b)=>(a.arrival||'').localeCompare(b.arrival||''));

  if(!list.length){ alert('Nessuna prenotazione per '+mName); return; }

  const dd=s=>{ if(!s) return '—'; const[yy,mm,gg]=s.split('-'); return gg+'/'+mm+'/'+yy; };
  const now=new Date();
  const oggi=String(now.getDate()).padStart(2,'0')+'/'+String(now.getMonth()+1).padStart(2,'0')+'/'+now.getFullYear();

  let txt='🏠 Casa Volterra — '+mName+'\n';
  txt+='─────────────────────\n\n';
  list.forEach(b=>{
    const name=gn(b)||'—';
    const tp=tot(b);
    const ch=(b.channel?.name||'Diretto').replace('VRBO / HomeAway','VRBO');
    let line=dd(b.arrival)+' → '+dd(b.departure);
    line+=' · '+name;
    if(tp>0) line+=' · '+tp+(tp===1?' ospite':' ospiti');
    line+=' · '+ch;
    txt+=line+'\n';
  });
  txt+='\n─────────────────────\n';
  txt+='Estratto il '+oggi;

  const btn=document.getElementById('cvcal-copy-btn');
  const ok=()=>{ btn.textContent='✅ Copiato!'; setTimeout(()=>btn.textContent='📋 Copia mese',2500); };
  if(navigator.clipboard?.writeText) navigator.clipboard.writeText(txt).then(ok).catch(()=>fb(txt));
  else fb(txt);
  function fb(t){ const ta=document.createElement('textarea'); ta.value=t;
    ta.style.cssText='position:fixed;opacity:0'; document.body.appendChild(ta);
    ta.select(); document.execCommand('copy'); document.body.removeChild(ta); ok(); }
}
</script>

<?php endif; // !is_wp_error ?>
</div><!-- #cvcal-wrap -->
<?php cvm_pul_css(); ?>
<?php
}

/* ── CSS ── */
function cvm_pul_css(){ ?>
<style>
*,*::before,*::after{box-sizing:border-box}
#cvcal-wrap{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:#f0f2f5;min-height:80vh;padding:0!important;margin:0!important;color:#111}

/* HEADER */
.cvcal-hdr{background:linear-gradient(135deg,#1a1a2e,#16213e);color:#fff;padding:12px 14px;display:flex;align-items:center;justify-content:space-between;gap:8px}
.ch-t{font-size:16px;font-weight:700} .ch-s{font-size:11px;opacity:.6;margin-top:2px}
.ch-act{display:flex;gap:7px;align-items:center}
.ch-btn{background:rgba(255,255,255,.15);border:none;color:#fff;font-size:13px;font-weight:700;padding:7px 11px;border-radius:8px;cursor:pointer;text-decoration:none;display:inline-block;white-space:nowrap}
.ch-green{background:#059669!important}

/* STATS */
.cvcal-stats{display:flex;gap:6px;padding:10px 12px;background:#fff;border-bottom:1px solid #e8e8e8;overflow-x:auto;scrollbar-width:none}
.cvcal-stats::-webkit-scrollbar{display:none}
.cs{flex-shrink:0;background:#f8f9fa;border-radius:10px;padding:7px 11px;text-align:center;min-width:55px;border:1px solid #eee}
.cs-g{background:#ecfdf5;border-color:#6ee7b7} .cs-o{background:#fff7ed;border-color:#fcd34d}
.cs-b{background:#eff6ff;border-color:#93c5fd} .cs-p{background:#f5f3ff;border-color:#c4b5fd}
.csn{font-size:18px;font-weight:800;line-height:1} .csl{font-size:10px;color:#888;font-weight:600;text-transform:uppercase;letter-spacing:.4px;margin-top:2px}

/* VIEW BAR */
.cvcal-vbar{background:#fff;border-bottom:2px solid #e0e0e0;display:flex;padding:0 14px}
.vt{padding:11px 14px;font-size:13px;font-weight:600;color:#888;text-decoration:none;border-bottom:3px solid transparent;margin-bottom:-2px}
.vt-on{color:#e74c3c;border-bottom-color:#e74c3c}

/* CALENDAR */
.cal-nav{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#fff;border-bottom:1px solid #eee}
.cal-mtitle{font-size:16px;font-weight:700}
.cal-navbtn{font-size:26px;font-weight:300;color:#555;text-decoration:none;padding:0 8px;line-height:1}
.cal-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:1px;background:#ccc}
.cal-dh{background:#f8f9fa;text-align:center;font-size:10px;font-weight:800;color:#999;text-transform:uppercase;padding:7px 2px}
/* Celle: default = VERDE (libero) */
.cal-c{background:#bbf7d0;min-height:80px;padding:4px 3px 3px;overflow:hidden;position:relative}
.cal-e{background:#f3f4f6;min-height:80px}
.cal-ev{cursor:pointer} .cal-ev:active{filter:brightness(.93)}
.cal-n{font-size:12px;font-weight:700;color:#166534;width:20px;height:20px;display:flex;align-items:center;justify-content:center;margin-bottom:2px}
.cal-td .cal-n{background:#e74c3c;color:#fff;border-radius:50%}
/* Rosso = occupato (CI, permanenza, turnover) */
.cal-ci   {background:#fca5a5} .cal-ci   .cal-n{color:#7f1d1d}
.cal-stay {background:#fca5a5} .cal-stay .cal-n{color:#7f1d1d}
.cal-turn {background:#f87171} .cal-turn .cal-n{color:#7f1d1d}
/* Verde = libero / check-out */
.cal-co   {background:#bbf7d0} .cal-co   .cal-n{color:#166534}

/* Info ospite nella cella */
.cel{display:flex;flex-direction:column;border-radius:4px;overflow:hidden;background:rgba(0,0,0,.09);margin-top:2px;width:100%}
.cel-bar{height:3px;width:100%}
.ob-ab{background:#FF5A5F} .ob-bk{background:#003580} .ob-vb{background:#1B5EAB}
.ob-ex{background:#c8860a} .ob-ta{background:#00A680} .ob-ag{background:#E40312} .ob-di{background:#059669}
.cel-lbl{font-size:8px;font-weight:800;text-transform:uppercase;letter-spacing:.3px;padding:1px 3px 0;line-height:1.4}
.cel-ci .cel-lbl{color:#7f1d1d} .cel-co .cel-lbl{color:#065f46}
.cel-nm{font-size:12px;font-weight:800;color:#111;padding:0 3px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;line-height:1.3}
.cel-px{font-size:9px;color:#444;padding:0 3px 2px;line-height:1}
.cel-sty{font-size:9.5px;font-weight:600;color:rgba(100,0,0,.6);font-style:italic;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;margin-top:3px;padding:0 2px}

/* Legend */
.cal-leg{display:flex;flex-wrap:wrap;gap:10px;padding:8px 14px;font-size:11px;color:#555;background:#fff;border-top:1px solid #eee;align-items:center}
.lb{display:inline-block;width:13px;height:13px;border-radius:3px;border:1px solid rgba(0,0,0,.1);vertical-align:middle;margin-right:3px}
.lb-free{background:#bbf7d0} .lb-occ{background:#fca5a5} .lb-co{background:#bbf7d0} .lb-turn{background:#f87171}

/* PANNELLO GIORNO */
#cvcal-panel{background:#f0f2f5;border-top:3px solid #e74c3c}
.panel-hdr{display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#fff;border-bottom:1px solid #eee;position:sticky;top:0;z-index:20}
.panel-ttl{font-size:15px;font-weight:700}
.panel-x{background:none;border:none;font-size:22px;color:#999;cursor:pointer;padding:2px 6px;border-radius:6px;line-height:1}
.panel-x:hover{background:#f0f0f0}
.panel-bd{padding:12px}

/* LIST */
.lst-tabs{display:flex;background:#fff;border-bottom:1px solid #ddd}
.lt{flex:1;display:flex;align-items:center;justify-content:center;gap:4px;padding:11px 6px;font-size:12px;font-weight:600;color:#888;text-decoration:none;border-bottom:3px solid transparent;white-space:nowrap}
.lt-on{color:#e74c3c;border-bottom-color:#e74c3c}
.ltc{background:#f0f0f0;border-radius:10px;padding:1px 5px;font-size:10px}
.lt-on .ltc{background:#fde8e8;color:#c0392b}
.lst-body{padding:12px;max-width:640px;margin:0 auto}
.lst-mgrp{margin-bottom:22px}
.lst-mhdr{display:flex;align-items:center;justify-content:space-between;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:#aaa;padding:4px 2px 8px}
.lst-mcnt{font-size:11px;background:#e9ecef;color:#777;padding:2px 8px;border-radius:10px;text-transform:none;letter-spacing:0;font-weight:600}

/* CARDS */
.cvcal-card{background:#fff;border-radius:13px;padding:13px;margin-bottom:10px;box-shadow:0 1px 4px rgba(0,0,0,.08);border-left:5px solid #e0e0e0}
.c-ci{border-left-color:#10b981;background:linear-gradient(to right,#f0fdf4,#fff 60%)}
.c-co{border-left-color:#f59e0b;background:linear-gradient(to right,#fffbeb,#fff 60%)}
.c-tom{border-left-color:#3b82f6} .c-fut{border-left-color:#8b5cf6} .c-old{border-left-color:#d1d5db;opacity:.7}
.cc-top{display:flex;align-items:flex-start;justify-content:space-between;gap:8px;margin-bottom:8px}
.cc-guest{font-size:18px;font-weight:700;line-height:1.2}
.cc-badge{flex-shrink:0;font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;white-space:nowrap}
.b-green{background:#dcfce7;color:#166534} .b-orange{background:#fef3c7;color:#92400e} .b-blue{background:#dbeafe;color:#1e40af}
.cc-nights{display:inline-block;font-size:12px;font-weight:600;color:#777;background:#f3f4f6;padding:2px 9px;border-radius:10px;margin-bottom:8px}
.cc-dates{display:grid;grid-template-columns:1fr 1fr;gap:7px;margin-bottom:8px}
.cc-dbox{background:#f8f9fa;border-radius:9px;padding:8px 10px}
.cc-dlbl{font-size:10px;font-weight:700;color:#999;text-transform:uppercase;letter-spacing:.4px;margin-bottom:3px}
.cc-dval{font-size:14px;font-weight:700} .cc-dtime{font-size:12px;color:#888;margin-top:2px}
.cc-meta{display:flex;flex-wrap:wrap;gap:5px;margin-bottom:4px;align-items:center}
.cc-pill{font-size:12px;font-weight:600;color:#555;background:#f0f2f5;padding:3px 9px;border-radius:20px}
.cc-notes{font-size:13px;color:#555;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:7px 9px;line-height:1.45;margin-top:4px}

/* OTA */
.ota{display:inline-block;font-size:11px;font-weight:700;padding:3px 9px;border-radius:5px}
.ota-ab{background:#FF5A5F;color:#fff} .ota-bk{background:#003580;color:#fff} .ota-vb{background:#1B5EAB;color:#fff}
.ota-ex{background:#FFC72C;color:#000} .ota-ta{background:#00A680;color:#fff} .ota-ag{background:#E40312;color:#fff}
.ota-go{background:#4285F4;color:#fff} .ota-di{background:#059669;color:#fff} .ota-xx{background:#6b7280;color:#fff}

/* EMPTY / ERROR */
.cvcal-empty{text-align:center;padding:48px 24px;color:#ccc}
.cvcal-empty span{font-size:48px;display:block;margin-bottom:10px}
.cvcal-err{display:flex;gap:12px;align-items:flex-start;background:#fef2f2;border:1px solid #fca5a5;border-radius:10px;padding:16px;margin:16px;color:#991b1b;font-size:14px;line-height:1.5}
.cvcal-err>span{font-size:22px;flex-shrink:0}
.cvcal-login{padding:32px;text-align:center;font-size:15px;color:#444}

/* RESPONSIVE ≥600px */
@media(min-width:600px){
  .ch-t{font-size:18px}
  .cal-c,.cal-e{min-height:90px}
  .cel-nm{font-size:13px}
  .cc-guest{font-size:19px}
  .lst-body,.panel-bd{padding:16px}
}
</style>
<?php }
