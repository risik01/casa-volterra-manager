<?php
/** Test della posta nel plugin, con un server IMAP e SMTP finto. Solo su un sito di prova. Uso: php tests/mail.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST'] = 'localhost:8088';
require $argv[1];
add_filter( 'wp_mail_from', static fn( $x ) => str_ends_with( $x, '@localhost' ) ? 'wordpress@example.it' : $x );
use CVM\Mail\{Box, Mime};
use CVM\Repo\{Bookings, Messages};
use CVM\{Secrets, Settings, Util};
$p = $f = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
global $wpdb;
wp_set_current_user( 1 );
Box::create_table();
$clean = static function () use ( $wpdb ): void {
	$wpdb->query( 'DELETE FROM ' . Box::table() );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}cvm_messages WHERE dedupe LIKE 'mail:%'" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}cvm_bookings WHERE uid LIKE 'zzmail:%'" );
	foreach ( array( 'cvm_smtp', 'cvm_mail2', 'cvm_mail_state' ) as $o ) {
		delete_option( $o );
	}
	delete_transient( 'cvm_mail_lock' );
	Secrets::set( 'smtp_password', '' );
	Secrets::set( 'mail2_password', '' );
};
$clean();
Settings::update( array( 'modules' => array( 'messages' => true ), 'property' => array( 'email' => 'casa@example.it' ) ) );

$one = "From: =?iso-8859-1?Q?Jos=E9_P=E9rez?= <jose@example.com>\r\nTo: casa@example.it\r\nSubject: =?UTF-8?B?" . base64_encode( 'Domanda à Volterra' ) . "?=\r\nMessage-ID: <a1@example.com>\r\nDate: Sun, 27 Dec 2026 10:00:00 +0100\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"xx\"\r\n\r\n--xx\r\nContent-Type: multipart/alternative; boundary=yy\r\n\r\n--yy\r\nContent-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nBuongiorno, c'=E8 posto? <script>x</script>\r\n\r\nIl giorno sab 26 dic 2026 alle 10:00 Casa <casa@example.it> ha scritto:\r\n> vecchio\r\n> testo\r\n--yy\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>altro</p>\r\n--yy--\r\n--xx\r\nContent-Type: application/pdf; name=\"doc.pdf\"\r\nContent-Disposition: attachment; filename*=UTF-8''pi%C3%B9%20doc.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode( 'PDFDATI' ) . "\r\n--xx--\r\n";
$two = "From: Notizie <news@example.org>\nTo: casa@example.it\nSubject: Sconti\nList-Unsubscribe: <x>\nMessage-ID: <n1@example.org>\nDate: Sun, 27 Dec 2026 10:01:00 +0100\nContent-Type: text/html; charset=utf-8\n\n<style>a{}</style><p>Ciao<br>a tutti</p>";
$tre = "From: Anna <anna@example.com>\nTo: casa@example.it\nSubject: Arrivo\nMessage-ID: <b1@example.com>\nDate: Sun, 27 Dec 2026 10:02:00 +0100\n\nArriviamo alle 18.";

$m = Mime::parse( $one );
check( 'José Pérez' === $m['from_name'] && 'jose@example.com' === $m['from'] && 'Domanda à Volterra' === $m['subject'] && str_starts_with( $m['body'], "Buongiorno, c'è posto?" ) && 'PDFDATI' === ( $m['files'][0]['data'] ?? '' ) && 'piu-doc.pdf' === $m['files'][0]['name'] && ! $m['auto'], 'email con accenti, testo e allegato', $m );
check( "Buongiorno, c'è posto? <script>x</script>" === Mime::fresh( $m['body'] ), 'solo il testo nuovo, senza quello citato', Mime::fresh( $m['body'] ) );
$n = Mime::parse( $two );
check( "Ciao\na tutti" === $n['body'] && $n['auto'], 'email in HTML e invio automatico riconosciuto', $n );
check( 'Ja' === Mime::fresh( "Ja\n\nAm 2. Dez. 2026 um 10:00 schrieb Casa <a@b.it>:\n> x\n> y" ), 'citazione in tedesco' );
$bad = Mime::parse( "From: x\n\n\xff\xfe" );
check( '' === $bad['from'], 'email malformata non blocca' );

$dir = sys_get_temp_dir() . '/cvmmail' . getmypid();
mkdir( $dir );
file_put_contents( "{$dir}/s.py", <<<'PY'
import socket,threading,sys,os,re,time
d=sys.argv[1]
def srv(port,fn):
    s=socket.socket(); s.setsockopt(1,2,1); s.bind(("127.0.0.1",port)); s.listen(9)
    while True:
        c,_=s.accept(); threading.Thread(target=fn,args=(c,),daemon=True).start()
def imap(c):
    f=c.makefile("rwb",0); f.write(b"* OK ciao\r\n")
    while True:
        l=f.readline()
        if not l: return
        t,_,r=l.decode().strip().partition(" "); u=r.upper()
        ids=sorted(int(x[:-4]) for x in os.listdir(d) if x.endswith(".eml"))
        if u.startswith("LOGIN"):
            if '"gi\\"usta"' not in r: f.write((t+" NO no\r\n").encode()); continue
        elif u.startswith("SELECT"): f.write(b"* 3 EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n")
        elif u.startswith("UID SEARCH UID"):
            a=int(re.search(r"UID (\d+):",u[10:]).group(1)); g=[i for i in ids if i>=a] or ids[-1:]
            f.write(("* SEARCH "+" ".join(map(str,g))+"\r\n").encode())
        elif u.startswith("UID SEARCH"): f.write(("* SEARCH "+" ".join(map(str,ids))+"\r\n").encode())
        elif u.startswith("UID FETCH"):
            i=u.split()[2]; b=open(d+"/"+i+".eml","rb").read()
            f.write(("* 1 FETCH (UID %s BODY[] {%d}\r\n"%(i,len(b))).encode()+b+b")\r\n")
        elif u.startswith("UID STORE"): open(d+"/seen","a").write(u.split()[2]+"\n")
        elif u.startswith("LIST"): f.write(b'* LIST (\\HasNoChildren) "." INBOX\r\n* LIST (\\Sent) "." "INBOX.Posta inviata"\r\n')
        elif u.startswith("APPEND"):
            n=int(re.search(r"\{(\d+)\}$",r).group(1)); f.write(b"+ ok\r\n"); b=b""
            while len(b)<n+2: b+=f.read(n+2-len(b))
            open(d+"/sent","wb").write(r.encode()+b"\n"+b)
        elif u.startswith("LOGOUT"): return
        f.write((t+" OK fatto\r\n").encode())
def smtp(c):
    f=c.makefile("rwb",0); f.write(b"220 ok\r\n"); n=0
    while True:
        l=f.readline()
        if not l: return
        u=l.strip().upper()
        if u.startswith(b"EHLO"): f.write(b"250-ok\r\n250 AUTH LOGIN\r\n")
        elif u.startswith(b"AUTH"): f.write(b"334 VXNlcm5hbWU6\r\n"); open(d+"/user","wb").write(f.readline()); f.write(b"334 UGFzc3dvcmQ6\r\n"); f.readline(); f.write(b"235 ok\r\n")
        elif u==b"DATA":
            f.write(b"354 ok\r\n"); b=b""
            while not b.endswith(b"\r\n.\r\n"): b+=f.readline()
            open(d+"/out","wb").write(b); f.write(b"250 ok\r\n")
        elif u.startswith(b"QUIT"): f.write(b"221 ok\r\n"); return
        else: f.write(b"250 ok\r\n")
threading.Thread(target=srv,args=(2143,imap),daemon=True).start()
threading.Thread(target=srv,args=(2125,smtp),daemon=True).start()
time.sleep(60)
PY
);
$pr = proc_open( array( 'python3', "{$dir}/s.py", $dir ), array(), $pp );
usleep( 900000 );
add_filter( 'cvm_imap_server', static fn() => 'tcp://127.0.0.1:2143' );
update_option( 'cvm_smtp', array( 'on' => true, 'user' => 'casa@example.it' ) );
Secrets::set( 'smtp_password', 'sbagliata' );
CVM\Direct\Smtp::init();
add_action( 'phpmailer_init', static function ( $x ) { $x->Host = '127.0.0.1'; $x->Port = 2125; $x->SMTPSecure = ''; $x->SMTPAutoTLS = false; }, PHP_INT_MAX );
$r = Box::pull();
check( 0 === $r['new'] && str_contains( $r['error'], 'password' ), 'password sbagliata: lo dice', $r );
Secrets::set( 'smtp_password', 'gi"usta' );
file_put_contents( "{$dir}/1.eml", $two );
$told = array();
add_action( 'cvm_mail_received', static function ( ...$a ) use ( &$told ) { $told[] = $a; }, 10, 4 );
$got = array();
add_action( 'cvm_message_received', static function ( $b, $t ) use ( &$got ) { $got[] = $t; }, 1, 2 );
$r = Box::pull();
check( 1 === $r['new'] && ! $told && 0 === Box::unread(), 'prima lettura: le email di prima ci sono, senza avvisi', $r );
$b = Bookings::upsert( array( 'uid' => 'zzmail:1', 'source' => 'direct', 'channel' => 'direct', 'status' => 'confirmed', 'email' => 'anna@example.com', 'first_name' => 'Anna', 'arrival' => Util::add_days( Util::today(), 20 ), 'departure' => Util::add_days( Util::today(), 22 ) ) )['id'];
file_put_contents( "{$dir}/2.eml", $one );
file_put_contents( "{$dir}/3.eml", $tre );
$r = Box::pull();
check( 2 === $r['new'] && 1 === count( $told ) && 'José Pérez' === $told[0][1] && 1 === Box::unread(), 'email nuova: una sola conversazione da leggere e un avviso', array( $r, $told ) );
check( array( 'Arriviamo alle 18.' ) === $got && 'Arriviamo alle 18.' === ( Messages::for_booking( $b )[0]['body'] ?? '' ), 'chi ha prenotato finisce nella sua conversazione', $got );
check( 0 === Box::pull()['new'], 'seconda lettura: niente doppioni' );
$t = Box::threads();
check( 2 === count( $t ) && in_array( 'jose@example.com', array_column( $t, 'other' ), true ), 'elenco delle conversazioni', array_column( $t, 'other' ) );
$id = (int) $told[0][0];
$_GET = array( 'mail' => $id );
ob_start(); CVM\Admin\MessagesPage::render(); $h = ob_get_clean();
check( str_contains( $h, 'Rispondi da casa@example.it' ) && str_contains( $h, 'piu-doc.pdf' ) && str_contains( $h, '&lt;script&gt;' ) && ! str_contains( $h, '<script>x' ), 'pagina della conversazione, senza codice eseguibile' );
check( 0 === Box::unread() && str_contains( (string) @file_get_contents( "{$dir}/seen" ), '2' ), 'letta qui, letta anche nella casella' );
$_GET = array( 'scrivi' => 1 );
ob_start(); CVM\Admin\MessagesPage::render(); $h = ob_get_clean();
check( str_contains( $h, 'data-mail-new' ), 'nuova email' );
$q = new WP_REST_Request( 'POST', "/cvm/v1/admin/mail/{$id}" );
$q->set_param( 'body', "Sì, c'è posto.\nA presto" );
$r   = rest_do_request( $q );
$out = (string) @file_get_contents( "{$dir}/out" );
$snt = (string) @file_get_contents( "{$dir}/sent" );
check( 200 === $r->get_status() && str_contains( $out, 'In-Reply-To: <a1@example.com>' ) && str_contains( $out, 'To: jose@example.com' ) && str_contains( $out, 'casa@example.it' ), 'risposta nella stessa conversazione', array( $r->get_data(), substr( $out, 0, 600 ) ) );
check( str_contains( $snt, '"INBOX.Posta inviata"' ) && str_contains( $snt, 'jose@example.com' ), 'copia nella posta inviata', substr( $snt, 0, 200 ) );
check( 2 === count( Box::flow( Box::find( $id ) ) ), 'la risposta si vede nella conversazione' );
add_filter( 'cvm_x', '__return_true' );
$s = CVM\Messages\Service::reply( Bookings::find( $b ), 'Vi aspettiamo' );
$out = (string) file_get_contents( "{$dir}/out" );
check( $s['ok'] && str_contains( $out, 'Subject: Re: Arrivo' ) && str_contains( $out, 'In-Reply-To: <b1@example.com>' ), 'risposta a chi ha prenotato: stesso oggetto', $s );
update_option( 'cvm_mail2', 'info@example.it' );
Secrets::set( 'mail2_password', 'gi"usta' );
$r   = Box::send( 'info', 'x@example.com', 'Prova', 'Testo' );
$out = (string) file_get_contents( "{$dir}/out" );
check( $r['ok'] && preg_match( '/^From: .*info@example\.it/m', $out ) && base64_encode( 'info@example.it' ) === trim( (string) file_get_contents( "{$dir}/user" ) ), 'dalla seconda casella, con il suo accesso', substr( $out, 0, 300 ) );
$a = rest_do_request( new WP_REST_Request( 'GET', '/cvm/v1/admin/app/threads' ) )->get_data();
$k = array_values( array_filter( $a['threads'] ?? array(), static fn( $x ) => 'm' === ( (string) $x['id'] )[0] ) );
check( (bool) $k, 'app: le email sono tra i messaggi', $a );
$a = rest_do_request( new WP_REST_Request( 'GET', "/cvm/v1/admin/app/mail/{$id}" ) )->get_data();
check( 'casa@example.it' === ( $a['box'] ?? '' ) && 2 === count( $a['flow'] ), 'app: conversazione', $a );
wp_set_current_user( 0 );
check( 401 === rest_do_request( $q )->get_status(), 'chi non gestisce non può rispondere' );
proc_terminate( $pr );
array_map( 'unlink', glob( "{$dir}/*" ) );
rmdir( $dir );
$clean();
echo "\n{$p} superati, {$f} falliti\n";
exit( $f ? 1 : 0 );
