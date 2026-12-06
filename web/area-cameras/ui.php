<?php
// index.php 経由なら $bust あり。直開き時は meta から取得
if (!isset($bust)) {
    if (is_file(__DIR__ . '/snapshot.inc.php')) {
        require_once __DIR__ . '/snapshot.inc.php';
        $meta0 = area_cam_snapshot_meta_from_files();
        $bust = (int) ($meta0['updated_at_unix'] ?? time());
    } else {
        $bust = time();
    }
}
$bust = (int) $bust;
$camStyleVersion = (string) (filemtime(__DIR__ . '/site.css') ?: time());
$graphStyleVersion = (string) (filemtime(__DIR__ . '/graph.css') ?: time());
$areaGraphStyleVersion = (string) (filemtime(__DIR__ . '/graph-layout.css') ?: time());
if (!isset($areaCamTimeDisplay) || !is_array($areaCamTimeDisplay)) {
    $areaCamTimeDisplay = area_cam_data_time_display_context();
}
?>
<!DOCTYPE html>
<html lang="ja">
    <head>
        <meta charset="UTF-8">
        <meta http-equiv='cache-control' content='no-cache'>
        <meta http-equiv='expires' content='0'>
        <meta http-equiv='pragma' content='no-cache'>
        <link href="site.css?v=<?= htmlspecialchars($camStyleVersion, ENT_QUOTES, 'UTF-8') ?>" media="all" rel="stylesheet" type="text/css">
        <link href="graph.css?v=<?= htmlspecialchars($graphStyleVersion, ENT_QUOTES, 'UTF-8') ?>" media="all" rel="stylesheet" type="text/css">
        <link href="graph-layout.css?v=<?= htmlspecialchars($areaGraphStyleVersion, ENT_QUOTES, 'UTF-8') ?>" media="all" rel="stylesheet" type="text/css">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1">
        <script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        <script src="./drawGraphs.js?v=<?= htmlspecialchars((string) (filemtime(__DIR__ . '/drawGraphs.js') ?: time()), ENT_QUOTES, 'UTF-8') ?>"></script>
        <title>混雑状況 デモ施設 デモ店</title>
        <link rel="icon" href="images/logo.svg">
        <script type="text/javascript">
            var now = new Date();
            var y = now.getFullYear();
            var m = now.getMonth() + 1;
            var d = now.getDate();
            var w = now.getDay();
            var wd = ['日', '月', '火', '水', '木', '金', '土'];
            var h = now.getHours();
            var mi = now.getMinutes();
            var s = now.getSeconds();
            var mm = ('0' + m).slice(-2);
            var dd = ('0' + d).slice(-2);
            var hh = ('0' + h).slice(-2);
            var mmi = ('0' + mi).slice(-2);
            var ss = ('0' + s).slice(-2);
            const camtype_array = ['cam-1','cam-2'];
            const pctype_array = ['cam-1','cam-2'];
            const type_id_array = ['type_a','type_b'];
            const density_array = ['density_low','density_mid','density_high'];
            let closed_flag_array = {type_a:1,type_b:1,type_c:1,type_d:1,type_e:1,type_f:1};
            let thenumber_array = [];
            const img_array = ['runtime/image1.jpg','runtime/image2.jpg'];
            const capacity_array = [5/1.00,5/1.00];
            const rate_border = {orange_line : 0.6, red_line : 0.8};
            /** Worker デプロイ後は window.AREA_CAM_WEATHER_API = '/api/weather' 等に差し替え可 */
            const WEATHER_API_URL = window.AREA_CAM_WEATHER_API || 'weather-proxy.php';
            /** 方式B: スナップショットのキャッシュバスト（画像・JSON） */
            var AREA_CAM_SNAPSHOT_BUST = <?php echo json_encode($bust); ?>;
            /** PHP実行環境の現在時刻で判定済み。ブラウザ時計は表示判定に使わない。 */
            var AREA_CAM_TIME_DISPLAY = <?php echo json_encode($areaCamTimeDisplay, JSON_UNESCAPED_UNICODE); ?>;
            var AREA_CAM_POLL_MS = 60000;
        </script>
    </head>
    <body  id="area-cam">
        <script type="text/javascript">
            const agent = window.navigator.userAgent.toLowerCase()
            if (agent.indexOf("msie") != -1 || agent.indexOf("trident") != -1) {
                var ie_shift = true;
            } else if (agent.indexOf("edg") != -1 || agent.indexOf("edge") != -1) {
            } else if (agent.indexOf("opr") != -1 || agent.indexOf("opera") != -1) {
            } else if (agent.indexOf("chrome") != -1) {
            } else if (agent.indexOf("safari") != -1) {
            } else if (agent.indexOf("firefox") != -1) {
            } else if (agent.indexOf("opr") != -1 || agent.indexOf("opera") != -1) {
            }
            $(function(){
                    if ( d >= 32 && d <= 32 ){
                        go_holiday(1);
                    }else if( w == 66){
                        go_holiday(0);
                    }else if (w == 10){
                        go_holiday(0);
                    }else{
                        go_holiday(0);
                    }
                    function go_holiday(flag){ 
                        if (flag == "1"){
                            $(".holiday").removeClass("hiding");
                            $(".holiday").addClass("appearing");
                        }else{
                            $(".ordinary").removeClass("hiding");
                            $(".ordinary").addClass("appearing");
                        }
                    }
                    function area_cam_with_bust(path, bust){
                        var b = (bust != null && bust !== '') ? bust : AREA_CAM_SNAPSHOT_BUST;
                        var sep = path.indexOf('?') >= 0 ? '&' : '?';
                        return path + sep + 'v=' + encodeURIComponent(b);
                    }
                    function area_cam_update_clock_from_server(timeDisplay){
                        var label = timeDisplay && typeof timeDisplay.label === 'string'
                            ? timeDisplay.label
                            : '日時未取得（時点）';
                        $('.present_time').text(label);
                    }
                    function area_cam_reset_congestion_ui(){
                        thenumber_array = [];
                        $('#type_a img.hone_0, #type_a img.hone_1, #type_b img.hone_0, #type_b img.hone_1')
                            .addClass('hiding').removeClass('appearing');
                        $('#type_a ul, #type_b ul, #whole_bld ul')
                            .addClass('hiding').removeClass('appearing appering');
                        $('#whole_bld #numof_customers').text('');
                        // 前回の高人数時に付いた色・影を除去し、当回の合計値だけで再描画する。
                        $('#meter_total .led[id]').css({ 'background-color': '', 'box-shadow': '' });
                    }
                    /** サーバ世代 + クライアント時刻でキャッシュを必ず破る */
                    function area_cam_make_client_bust(serverBust){
                        var base = (serverBust != null && serverBust !== '') ? serverBust : AREA_CAM_SNAPSHOT_BUST;
                        return String(base) + '_' + String(Date.now());
                    }
                    /** 最新スナップショットの画像を必ず読む（ブラウザキャッシュ回避） */
                    function area_cam_bust_camera_images(bust){
                        var v = (bust != null && bust !== '') ? bust : AREA_CAM_SNAPSHOT_BUST;
                        AREA_CAM_SNAPSHOT_BUST = v;
                        $('img.hone_0').each(function(){
                            this.src = area_cam_with_bust('runtime/image1.jpg', v);
                        });
                        $('img.hone_1').each(function(){
                            this.src = area_cam_with_bust('runtime/image2.jpg', v);
                        });
                    }
                    function area_cam_apply_congestion_json(jsondata, timeDisplay){
                        if(!jsondata || !jsondata.length){ return; }
                        area_cam_reset_congestion_ui();
                        data = jsondata;
                        for ( var i = 0 ; i < 2 ; i++ ){
                            if(!data[i]){ continue; }
                            level_it(data[i].type, data[i].level, data[i].image_index, data[i].locked_down, data[i].people_number);
                            image_it(data[i].type, data[i].level, data[i].image_index, data[i].locked_down, data[i].people_number);
                            count_total(data[i].type, data[i].level, data[i].image_index, data[i].locked_down, data[i].people_number);
                        }
                        // 表示日時 = DB/スナップショットの time をPHPサーバー時刻で判定した結果。
                        area_cam_update_clock_from_server(timeDisplay || AREA_CAM_TIME_DISPLAY);
                    }
                    function area_cam_load_congestion(bust, timeDisplay){
                        var v = (bust != null && bust !== '') ? bust : AREA_CAM_SNAPSHOT_BUST;
                        // getJSON は cache 制御しづらいため ajax + cache:false
                        $.ajax({
                            url: area_cam_with_bust('runtime/area_data.json', v),
                            dataType: 'json',
                            cache: false,
                            timeout: 20000
                        }).done(function(jsondata){
                            area_cam_apply_congestion_json(jsondata, timeDisplay || AREA_CAM_TIME_DISPLAY);
                        }).fail(function(){
                            $('.present_time').text('日時未取得（時点）');
                        });
                    }
                    /**
                     * 方式B: フルリロードしない。
                     * 約60秒ごとに refresh_snapshot.php を呼び、古ければサーバが DB 再取得、
                     * その後 JSON・カメラ画像・グラフ・天気を非同期差し替えする。
                     */
                    var AREA_CAM_POLL_TIMER = null;
                    var AREA_CAM_POLL_IN_FLIGHT = false;
                    function area_cam_poll_snapshot(){
                        if(AREA_CAM_POLL_IN_FLIGHT){ return; }
                        AREA_CAM_POLL_IN_FLIGHT = true;
                        $.ajax({
                            url: 'refresh_snapshot.php',
                            dataType: 'json',
                            cache: false,
                            timeout: 55000
                        }).done(function(res){
                            var serverBust = (res && res.updated_at_unix) ? res.updated_at_unix : Date.now();
                            if(res && res.meta && res.meta.updated_at_unix){
                                serverBust = res.meta.updated_at_unix;
                            }
                            if(res && res.time_display){
                                AREA_CAM_TIME_DISPLAY = res.time_display;
                            }
                            // 毎ポールで URL を変え、画像/JSON のブラウザキャッシュを確実に無効化
                            var clientBust = area_cam_make_client_bust(serverBust);
                            AREA_CAM_SNAPSHOT_BUST = clientBust;
                            area_cam_bust_camera_images(clientBust);
                            area_cam_load_congestion(clientBust, AREA_CAM_TIME_DISPLAY);
                            if(typeof updateGraph === 'function'){
                                try { updateGraph(); } catch(e) {}
                            }
                            if(typeof load_weather === 'function'){
                                try { load_weather(); } catch(e) {}
                            }
                        }).fail(function(){
                            // 更新API失敗時も手元スナップショットを再読込（時刻は JSON の time）
                            var clientBust = area_cam_make_client_bust(AREA_CAM_SNAPSHOT_BUST);
                            AREA_CAM_SNAPSHOT_BUST = clientBust;
                            area_cam_load_congestion(clientBust, AREA_CAM_TIME_DISPLAY);
                        }).always(function(){
                            AREA_CAM_POLL_IN_FLIGHT = false;
                        });
                    }
                    /** setInterval だとタブ抑制でズレやすいので、完了後に次を積む */
                    function area_cam_schedule_next_poll(ms){
                        if(AREA_CAM_POLL_TIMER){ clearTimeout(AREA_CAM_POLL_TIMER); }
                        AREA_CAM_POLL_TIMER = setTimeout(function(){
                            area_cam_poll_snapshot();
                            area_cam_schedule_next_poll(AREA_CAM_POLL_MS);
                        }, ms);
                    }
                    area_cam_load_congestion(null, AREA_CAM_TIME_DISPLAY);
                    function wx_icon_html(key){
                        /* inline SVG — no external icon CDN */
                        var k = key || 'unknown';
                        var common = 'class="wx-svg" viewBox="0 0 48 48" aria-hidden="true"';
                        if(k === 'sunny'){
                            return '<svg '+common+'><circle cx="24" cy="24" r="10" fill="#ffd54a"/><g stroke="#ffd54a" stroke-width="3" stroke-linecap="round"><path d="M24 4v6M24 38v6M4 24h6M38 24h6M9 9l4 4M35 35l4 4M9 39l4-4M35 13l4-4"/></g></svg>';
                        }
                        if(k === 'partly_cloudy'){
                            return '<svg '+common+'><circle cx="18" cy="18" r="8" fill="#ffd54a"/><path d="M16 34h18a8 8 0 0 0 0-16 11 11 0 0 0-21 4 7 7 0 0 0 3 12z" fill="#e8eef8"/></svg>';
                        }
                        if(k === 'cloudy'){
                            return '<svg '+common+'><path d="M14 34h20a9 9 0 0 0 0-18 12 12 0 0 0-23 5 8 8 0 0 0 3 13z" fill="#d5dde9"/></svg>';
                        }
                        if(k === 'rain'){
                            return '<svg '+common+'><path d="M14 28h20a9 9 0 0 0 0-18 12 12 0 0 0-23 5 8 8 0 0 0 3 13z" fill="#c5d0e0"/><g stroke="#7ec8ff" stroke-width="2.5" stroke-linecap="round"><path d="M18 34v6M24 33v7M30 34v6"/></g></svg>';
                        }
                        if(k === 'snow'){
                            return '<svg '+common+'><path d="M14 28h20a9 9 0 0 0 0-18 12 12 0 0 0-23 5 8 8 0 0 0 3 13z" fill="#c5d0e0"/><g fill="#fff"><circle cx="18" cy="36" r="2"/><circle cx="24" cy="38" r="2"/><circle cx="30" cy="36" r="2"/></g></svg>';
                        }
                        if(k === 'fog'){
                            return '<svg '+common+'><g stroke="#cfd8e6" stroke-width="3" stroke-linecap="round"><path d="M10 18h28M12 25h24M14 32h20"/></g></svg>';
                        }
                        return '<svg '+common+'><circle cx="24" cy="24" r="10" fill="#9aa7bc"/></svg>';
                    }
                    function wx_show_error(msg){
                        $('#wx_place').text('—');
                        $('#wx_temp').text('—');
                        $('#wx_sky_text').text(msg || '取得できませんでした');
                        $('#wx_sky_detail').text('').prop('hidden', true);
                        $('#wx_sky_icon').html(wx_icon_html('unknown'));
                        $('#wx_max').text('—');
                        $('#wx_min').text('—');
                        $('#wx_hourly').empty().append(
                            $('<p class="wx-hourly-empty"/>').text('天気データを取得できませんでした')
                        );
                        $('#weather_attribution').text('※天気情報を取得できませんでした。しばらくして再読み込みしてください。');
                        $('#weather_info').removeClass('hiding').addClass('appearing');
                    }
                    function normalize_weather_display(d){
                        if(!d || typeof d !== 'object'){ return null; }
                        // 旧形式（current_line のみ）や不完全キャッシュ向けフォールバック
                        if((d.temp_c == null || d.temp_c === '') && d.current_line){
                            var m = String(d.current_line).match(/([0-9]+(?:\.[0-9]+)?)\s*℃/);
                            if(m){ d.temp_c = Number(m[1]); }
                            if(!d.sky_ja){
                                var sm = String(d.current_line).match(/℃\s*([^\s（(]+)/);
                                if(sm){ d.sky_ja = sm[1]; }
                            }
                        }
                        if(!d.place){ d.place = '—'; }
                        if(!d.icon && d.sky_ja){
                            var s = String(d.sky_ja);
                            if(s.indexOf('雨') >= 0){ d.icon = 'rain'; }
                            else if(s.indexOf('雪') >= 0){ d.icon = 'snow'; }
                            else if(s.indexOf('曇') >= 0 || s.indexOf('くもり') >= 0){ d.icon = 'cloudy'; }
                            else if(s.indexOf('晴') >= 0){ d.icon = 'sunny'; }
                            else { d.icon = 'unknown'; }
                        }
                        if(!d.hourly){ d.hourly = []; }
                        return d;
                    }
                    function wx_short_sky_label(value){
                        var full = String(value || '').replace(/\s+/g, ' ').trim();
                        if(full === ''){ return '—'; }
                        var chars = Array.from(full);
                        if(chars.length <= 12){ return full; }
						var firstSentence = full.split(/[。．、，]/, 1)[0].trim();
						var firstClause = firstSentence.split(/(?:のち|一時)/, 1)[0].trim();
						if(firstClause && Array.from(firstClause).length <= 12){ return firstClause; }
                        return chars.slice(0, 12).join('') + '…';
                    }
                    function render_weather_widget(d){
                        d = normalize_weather_display(d);
                        if(!d){ wx_show_error('データ形式エラー'); return; }
                        $('#wx_place').text(d.place || '—');
                        var tNum = (d.temp_c != null && d.temp_c !== '') ? Number(d.temp_c) : NaN;
                        var t = isFinite(tNum) ? Math.round(tNum) : '—';
                        $('#wx_temp').text(String(t));
                        var skySource = String(d.sky_ja || d.sky_detail || '').trim();
                        var skyLabel = wx_short_sky_label(skySource);
                        var skyDetail = String(d.sky_detail || (skySource !== skyLabel ? skySource : '')).trim();
                        $('#wx_sky_text').text(skyLabel);
                        $('#wx_sky_detail').text(skyDetail).prop('hidden', skyDetail === '' || skyDetail === skyLabel);
                        $('#wx_sky_icon').html(wx_icon_html(d.icon));
                        var tmax = (d.temp_max_c != null && d.temp_max_c !== '') ? Math.round(Number(d.temp_max_c)) : '—';
                        var tmin = (d.temp_min_c != null && d.temp_min_c !== '') ? Math.round(Number(d.temp_min_c)) : '—';
                        if(!isFinite(Number(tmax))){ tmax = '—'; }
                        if(!isFinite(Number(tmin))){ tmin = '—'; }
                        $('#wx_max_label').text(d.temp_max_label || '最高');
                        $('#wx_min_label').text(d.temp_min_label || '最低');
                        $('#wx_max').text(String(tmax));
                        $('#wx_min').text(String(tmin));
                        if(d.attribution){
                            $('#weather_attribution').text(d.attribution);
                        }
                        // 下段: 気象庁の降水確率（公式）。推定気温は出さない
                        var hours = d.timeline || d.hourly || [];
                        var $row = $('#wx_hourly').empty();
                        if(hours.length === 0){
                            if(!isFinite(tNum)){
                                $row.append($('<p class="wx-hourly-empty"/>').text('天気データを再取得しています…'));
                            } else {
                                $row.append($('<p class="wx-hourly-empty"/>').text('降水確率の時間帯はありません'));
                            }
                        } else {
                            for(var i = 0; i < hours.length; i++){
                                var h = hours[i];
                                var val = h.value_label;
                                if(val == null || val === ''){
                                    if(h.pop != null && h.pop !== ''){ val = String(h.pop) + '%'; }
                                    else { val = '—'; }
                                }
                                var cell = $('<div class="wx-hour" role="listitem"/>');
                                cell.append($('<div class="wx-hour-label"/>').text(h.label || h.hour || ''));
                                cell.append($('<div class="wx-hour-icon"/>').html(wx_icon_html(h.icon)));
                                cell.append($('<div class="wx-hour-temp wx-hour-pop"/>').text(String(val)));
                                $row.append(cell);
                            }
                        }
                        $('#weather_info').removeClass('hiding').addClass('appearing');
                    }
                    function load_weather(){
                        var base = WEATHER_API_URL || 'weather-proxy.php';
                        // キャッシュで古い JSON が残ると temp_c / hourly が無く「取得中」のままになる
                        var url = base + (base.indexOf('?') >= 0 ? '&' : '?') + '_ts=' + Date.now();
                        $.ajax({
                            url: url,
                            dataType: 'json',
                            cache: false,
                            timeout: 20000
                        }).done(function(payload){
                            if(payload && payload.error && !payload.display){
                                wx_show_error('取得失敗');
                                return;
                            }
                            if(payload && payload.display){
                                render_weather_widget(payload.display);
                                return;
                            }
                            wx_show_error('応答が不正です');
                        }).fail(function(xhr){
                            var detail = (xhr && xhr.status) ? ('HTTP ' + xhr.status) : '通信エラー';
                            wx_show_error(detail);
                        });
                    }
                    load_weather();
                    // 方式B: 毎分フルリロード廃止 → 約60秒ごとに API + JSON/画像/天気を非同期差し替え
                    // 日時表示は area_cam_load_congestion → area_data.json の time から更新
                    area_cam_schedule_next_poll(AREA_CAM_POLL_MS);
                    // タブ復帰時はすぐ1回取り直す（開きっぱなしで古い表示のままになるのを防ぐ）
                    document.addEventListener('visibilitychange', function(){
                        if(document.visibilityState === 'visible'){
                            area_cam_poll_snapshot();
                            area_cam_schedule_next_poll(AREA_CAM_POLL_MS);
                        }
                    });
                    $('.nv dd').on('click',function(){
                            $('.nv dt').css('color','lightblue');
                            $('.nv dd').css('color','lightblue');
                            $(this).css('color','white');
                            $(this).prev().css('color','white');
                            $('.box').removeClass('appearing');
                            $('.box').addClass('hiding');
                            $('.nv').addClass('appearing');
                            $('.nvdead').addClass('appearing');
                            if($(this).attr('class') == 'ginza'){
                                $('#type_a, #type_b, #type_c, #type_d').removeClass('hiding');
                                $('#type_a, #type_b, #type_c, #type_d').addClass('appearing');
                            }else if($(this).attr('class') == 'station'){
                                $('#type_f').removeClass('hiding');
                                $('#type_f').addClass('appearing');
                            }else{
                                $('#type_e').removeClass('hiding');
                                $('#type_e').addClass('appearing');
                            }
                    });
                    function lock_it(thelevel){
                        if(thelevel > 2 ){
                            if(thelevel === 9999){
                                $("ul.lock_down").removeClass("hiding");
                                $("ul.lock_down").addClass("appearing");
                            }else{
                                $("ul.lock_down").removeClass("appearing");
                                $("ul.lock_down").addClass("hiding");
                            }
                        }
                    }
                    function image_it(thetype,thelevel,theimage,thelockdown,thepeoplenumber){ 
                        var camtype_index = camtype_array.indexOf(thetype);
                        if(camtype_index === -1){
                            return false; 
                        }else{
                            var type_id =type_id_array[camtype_index];
                            select_image(type_id,theimage);
                        }
                    }	
                    function select_image(type_id,theimage){
                        $("#" + type_id + " img.hone_"+ theimage).removeClass("hiding");
                        $("#" + type_id + " img.hone_"+ theimage).addClass("appearing");
                    }
                    function level_it(thetype,thelevel,theimage,thelockdown,thepeoplenumber){ 
                        var camtype_index = camtype_array.indexOf(thetype);
                        if(camtype_index == -1){
                            return;
                        }
                        var type_id =type_id_array[camtype_index];
                        $("#" + type_id + " ul." + density_array[thelevel]).removeClass("hiding");
                        $("#" + type_id + " ul." + density_array[thelevel]).addClass("appering");
                    }
                    function count_it(thetype,thelevel,theimage,thelockdown,thepeoplenumber){ 
                        var pctype_index = pctype_array.indexOf(thetype);
                        if(pctype_index == -1){
                            return;
                        }
                        var rate_result = thepeoplenumber / capacity_array[pctype_index];
                        var pctype_id = "pctype_"+pctype_index;
                        if(isNaN(rate_result)){
                            $("#" + pctype_id + " p.num_" + thelevel).removeClass("hiding");
                            $("#" + pctype_id + " p.num_" + thelevel).addClass("appearing");
                            $("#" + pctype_id + " p.num_" + thelevel).css('color','blue');
                            return;
                        }else{
                            if(rate_result < rate_border.orange_line){
                                var level_from_thepeoplenumber = 0;
                            }else if(rate_result >= rate_border.red_line){
                                var level_from_thepeoplenumber = 2;
                            }else{
                                var level_from_thepeoplenumber = 1;
                            }
                        }
                        $("#" + pctype_id + " p.num_" + level_from_thepeoplenumber).removeClass("hiding");
                        $("#" + pctype_id + " p.num_" + level_from_thepeoplenumber).addClass("appering");
                    }
                    function count_total(thetype,thelevel,theimage,thelockdown,thepeoplenumber){ 
                        var pctype_index = pctype_array.indexOf(thetype);
                        if(pctype_index == -1){
                            return;
                        }else if(pctype_index == 0){
                            thenumber_array[0] = thepeoplenumber;
                        }else if(pctype_index == 1){
                            thenumber_array[1]= thepeoplenumber;  
                            var pc_sum = thenumber_array[0] + thenumber_array[1];
                            var capacity_sum = (capacity_array[0] + capacity_array[1])
                            var rate_result_total = pc_sum / (capacity_array[0] + capacity_array[1]);
                            if(isNaN(rate_result_total)){
                                $("#whole_bld ul.density_low").removeClass("hiding");
                                $("#whole_bld ul.density_low").addClass("appearing");
                                $('#whole_bld li').css('color','blue');
                                return;
                            }else{
                                $("#whole_bld #numof_customers").text(pc_sum);
                                if(rate_result_total < rate_border.orange_line){
                                    $("#whole_bld ul.density_low").removeClass("hiding");
                                    $("#whole_bld ul.density_low").addClass("appearing");
                                }else if(rate_result_total >= rate_border.red_line){
                                    $("#whole_bld ul.density_high").removeClass("hiding");
                                    $("#whole_bld ul.density_high").addClass("appearing");
                                }else{
                                    $("#whole_bld ul.density_mid").removeClass("hiding");
                                    $("#whole_bld ul.density_mid").addClass("appearing");
                                }
                            }
                            led_it(rate_result_total);
                        }
                    }
                    function led_it(rate_result_total){
                        var led_meter_val = Math.round( 10 * rate_result_total );
                        for ( var k = 1 ; k <= led_meter_val ; k++ ){
                            var led_color = 'hsl('+(145-16*k)+','+100+'%,'+45+'%)';
                            $('#led_'+k).css('background-color',led_color);
                            var shadow_color = 'rgba(' +(25*k)+ ',' +(230-k*16)+ ',' + (91-k*8)+',0.17)';
                            $('#led_'+k).css('box-shadow','0px 1px 5px 2px '+shadow_color);
                        }
                    }
                    function meter_it(thetype,thepeoplenumber){
                        var pctype_index = pctype_array.indexOf(thetype);
                        if(pctype_index == -1){
                            return;
                        }
                        var pcmeter_val = 100 * thepeoplenumber / capacity_array[pctype_index];
                        $('#pcmeter_'+pctype_index+' .rect .bar').css('width',pcmeter_val+'%');
                        var bar_color = 'hsl('+(99-Math.round( pcmeter_val ))+','+87+'%,'+55+'%)';
                        $('#pcmeter_'+pctype_index+' .rect .bar').css('background-color',bar_color);
                    }
                    function closed_scheduler_weekday(){ 
                        var time_closed_array = [
                        {"type_a" : [{"st1":0000,"end1":2400}]},
                        {"type_b" : [{"st1":0000,"end1":2400}]},
                        {"type_c" : [{"st1":0000,"end1":2400}]},
                        {"type_d" : [{"st1":0000,"end1":2400}]},
                        {"type_e" : [{"st1":0000,"end1":2400}]},
                        {"type_f" : [{"st1":0000,"end1":2400}]}
                        ];
                        var the_time = hh + mmi ;
                        var type_a_st1 = time_closed_array[0].type_a[0].st1;
                        var type_a_end1 = time_closed_array[0].type_a[0].end1;
                        var type_b_st1 = time_closed_array[1].type_b[0].st1;
                        var type_b_end1 = time_closed_array[1].type_b[0].end1;
                        var type_c_st1 = time_closed_array[2].type_c[0].st1;
                        var type_c_end1 = time_closed_array[2].type_c[0].end1;
                        var type_d_st1 = time_closed_array[3].type_d[0].st1;
                        var type_d_end1 = time_closed_array[3].type_d[0].end1;
                        var type_e_st1 = time_closed_array[4].type_e[0].st1;
                        var type_e_end1 = time_closed_array[4].type_e[0].end1;
                        var type_e_st1 = time_closed_array[5].type_e[0].st1;
                        var type_e_end1 = time_closed_array[5].type_e[0].end1;
                        if( the_time >= type_a_st1 && the_time < type_a_end1 ){
                            closed_flag_array["type_a"] = 0;
                            closed_flag_array["type_b"] = 0;
                            closed_flag_array["type_c"] = 0;
                            closed_flag_array["type_d"] = 0;
                            closed_flag_array["type_e"] = 0;
                            closed_flag_array["type_f"] = 0;
                        }else{
                            closed_flag_array["type_a"] = 1;
                            closed_flag_array["type_b"] = 1;
                            closed_flag_array["type_c"] = 1;
                            closed_flag_array["type_d"] = 1;
                            closed_flag_array["type_e"] = 1;
                            closed_flag_array["type_f"] = 1;
                        }
                    }
                    function closed_scheduler_saturday(){ 
                        var time_closed_array = [
                        {"type_a" : [{"st1":0000,"end1":2400}]},
                        {"type_b" : [{"st1":0000,"end1":2400}]},
                        {"type_c" : [{"st1":0000,"end1":2400}]},
                        {"type_d" : [{"st1":0000,"end1":2400}]},
                        {"type_e" : [{"st1":0000,"end1":2400}]},
                        {"type_f" : [{"st1":0000,"end1":2400}]}
                        ];
                        var the_time = hh + mmi ;
                        var type_a_st1 = time_closed_array[0].type_a[0].st1;
                        var type_a_end1 = time_closed_array[0].type_a[0].end1;
                        var type_b_st1 = time_closed_array[1].type_b[0].st1;
                        var type_b_end1 = time_closed_array[1].type_b[0].end1;
                        var type_c_st1 = time_closed_array[2].type_c[0].st1;
                        var type_c_end1 = time_closed_array[2].type_c[0].end1;
                        var type_d_st1 = time_closed_array[3].type_d[0].st1;
                        var type_d_end1 = time_closed_array[3].type_d[0].end1;
                        var type_e_st1 = time_closed_array[4].type_e[0].st1;
                        var type_e_end1 = time_closed_array[4].type_e[0].end1;
                        var type_f_st1 = time_closed_array[5].type_f[0].st1;
                        var type_f_end1 = time_closed_array[5].type_f[0].end1;
                        if( the_time >= type_a_st1 && the_time < type_a_end1 ){
                            closed_flag_array["type_a"] = 0;
                            closed_flag_array["type_b"] = 0;
                            closed_flag_array["type_c"] = 0;
                            closed_flag_array["type_d"] = 0;
                            closed_flag_array["type_e"] = 0;
                            closed_flag_array["type_f"] = 0;
                        }else{
                            closed_flag_array["type_a"] = 1;
                            closed_flag_array["type_b"] = 1;
                            closed_flag_array["type_c"] = 1;
                            closed_flag_array["type_d"] = 1;
                            closed_flag_array["type_e"] = 1;
                            closed_flag_array["type_f"] = 1;
                        }
                    }
                    function closed_scheduler_sunday(){ 
                        var time_closed_array = [
                        {"type_a" : [{"st1":0000,"end1":2400}]},
                        {"type_b" : [{"st1":0000,"end1":2400}]},
                        {"type_c" : [{"st1":0000,"end1":2400}]},
                        {"type_d" : [{"st1":0000,"end1":2400}]},
                        {"type_e" : [{"st1":0000,"end1":2400}]},
                        {"type_f" : [{"st1":0000,"end1":2400}]}
                        ];
                        var the_time = hh + mmi ;
                        var type_a_st1 = time_closed_array[0].type_a[0].st1;
                        var type_a_end1 = time_closed_array[0].type_a[0].end1;
                        var type_b_st1 = time_closed_array[1].type_b[0].st1;
                        var type_b_end1 = time_closed_array[1].type_b[0].end1;
                        var type_c_st1 = time_closed_array[2].type_c[0].st1;
                        var type_c_end1 = time_closed_array[2].type_c[0].end1;
                        var type_d_st1 = time_closed_array[3].type_d[0].st1;
                        var type_d_end1 = time_closed_array[3].type_d[0].end1;
                        var type_e_st1 = time_closed_array[4].type_e[0].st1;
                        var type_e_end1 = time_closed_array[4].type_e[0].end1;
                        var type_f_st1 = time_closed_array[5].type_f[0].st1;
                        var type_f_end1 = time_closed_array[5].type_f[0].end1;
                        if( the_time >= type_a_st1 && the_time < type_a_end1 ){
                            closed_flag_array["type_a"] = 0;
                            closed_flag_array["type_b"] = 0;
                            closed_flag_array["type_c"] = 0;
                            closed_flag_array["type_d"] = 0;
                            closed_flag_array["type_e"] = 0;
                            closed_flag_array["type_f"] = 0;
                        }else{
                            closed_flag_array["type_a"] = 1;
                            closed_flag_array["type_b"] = 1;
                            closed_flag_array["type_c"] = 1;
                            closed_flag_array["type_d"] = 1;
                            closed_flag_array["type_e"] = 1;
                            closed_flag_array["type_f"] = 1;
                        }
                    }
                    function go_closed(selector){
                        if(closed_flag_array[selector] === 1){
                            $(".ordinary").removeClass("appearing");
                            $(".ordinary").addClass("hiding");
                            $(".closed").removeClass("hiding");
                            $(".closed").addClass("appearing");
                        } else {
                            $(".closed").removeClass("appearing");
                            $(".closed").addClass("hiding");
                            $(".ordinary").removeClass("hiding");
                            $(".ordinary").addClass("appearing");
                        }
                    }
                    function graph_it(graph_id,when_start,when_end){
                        if(ie_shift == true){
                            return;
                        }else{
                            $('#'+ graph_id).removeClass("hiding");
                            $('#'+ graph_id).addClass("appearing");
                            var graph_json = graph_id + '.json';
                            $.getJSON(graph_json, function(jsondata){
                                    grf_data = jsondata;
                                    var starting_gap = when_start - grf_data[0][0];
                                    if(starting_gap < 0){
                                        var from_nth = 0;
                                        var till_nth = when_end + starting_gap ;
                                    }else{
                                        var from_nth = starting_gap ;
                                        var till_nth = when_end ;
                                    }
                                    for ( var i = from_nth ; i <= till_nth ; i++ ){
                                        var bar_level = grf_data[i][1] + 1 ;
                                        $('#'+ graph_id + ' dl.container').append("<dt style=\"height:" + bar_level + "rem;\"><\/dt><dd>" + grf_data[i][0] + "<\/dd>");
                                        }
                                });
                            }
                        }
                });		
            </script>
            <section id="wrap">
                <img id="logo" src="images/logo.svg">
                <section class="sheet ordinary hiding">
                    <h1 id="client" class="xlarge"><p><span class="store-name">デモ施設</span> デモ店 混雑状況</p></h1>
                    <h1 id="client" class="pc"><p><span class="store-name">デモ施設</span></p></h1>
                    <h1 id="client" class="mobile"><p><span class="store-name">デモ施設</span></p></h1>
                    <h2 id="place" class="pc" style="clear:both;">デモ店 混雑状況</h2>
                    <h2 id="place" class="mobile" style="clear:both;">デモ店 混雑状況</h2>
                    <p class="present_time">更　新　中</p>
                    <section id="whole_bld" class="box">
                        <ul class="density_low hiding" style="color:white;">
                            <li><span class="seat">現在：</span><span id="numof_customers"></span>人です</li>
                            <li>快適にご利用できます</li>
                        </ul>
                        <ul class="density_mid hiding" style="color:yellow;">
                            <li><span class="seat">現在：</span><span id="numof_customers"></span>人です</li>
                            <li>ご来店をお待ちしております</li>
                        </ul>
                        <ul class="density_high hiding" style="color:darkorange;">
                            <li><span class="seat">現在：</span><span id="numof_customers"></span>人です</li>
                            <li>少々混みあっています</li>
                        </ul>
                        <ul class="lock_down hiding" style="color:red;">
                            <li><img src="images/density_high.png"></li>
                            <li>入場制限中です</li>
                            <li></li>
                        </ul>
                        <div class="led_meter" id="meter_total">
                            <div class="led" style="background-color:#0082cc;border:none;"></div>
                            <div class="led" id="led_1"></div>
                            <div class="led" id="led_2"></div>
                            <div class="led" id="led_3"></div>
                            <div class="led" id="led_4"></div>
                            <div class="led" id="led_5"></div>
                            <div class="led" id="led_6"></div>
                            <div class="led" id="led_7"></div>
                            <div class="led" id="led_8"></div>
                            <div class="led" id="led_9"></div>
                            <div class="led" id="led_10"></div>
                            <p id="scale_0">0人</p>
                            <p id="scale_50"></p>
                            <p id="scale_100">10人</p>
                        </div>
                    </section>
                    <section id="horizon">
                        <section id="type_a" class="box">
                            <img class="hone_0 hiding" src="runtime/image1.jpg?v=<?php echo (int)$bust; ?>" loading="lazy">
                            <img class="hone_1 hiding" src="runtime/image2.jpg?v=<?php echo (int)$bust; ?>" loading="lazy">
                            <p class="note">※プライバシー保護のため人物は棒人形CGに変換されます</p>
                        </section>
                        <section id="type_b" class="box">
                            <img class="hone_0 hiding" src="runtime/image1.jpg?v=<?php echo (int)$bust; ?>" loading="lazy">
                            <img class="hone_1 hiding" src="runtime/image2.jpg?v=<?php echo (int)$bust; ?>" loading="lazy">
                            <p class="note">※プライバシー保護のため人物は棒人形CGに変換されます</p>
                        </section>
                        <section id="type_c" class="box hiding">
                            <h3 class="pc">type_c カメラ設置場所</h3>
                            <h3 class="mobile">type_c カメラ設置場所</h3>
                            <ul class="density_low hiding">
                                <li><img src="images/density_low_man.png"></li>
                                <li>ソーシャルディスタンスは<br>確保できています</li>
                            </ul>
                            <ul class="density_mid hiding">
                                <li><img src="images/density_mid.png"></li>
                                <li>ソーシャルディスタンスに<br>ご留意が必要です</li>
                            </ul>
                            <ul class="density_high hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>混んでおります</li>
                                <li>ソーシャルディスタンスを<br>確保してください</li>
                            </ul>
                            <ul class="lock_down hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>入場制限中です</li>
                                <li></li>
                            </ul>
                            <ul class="closed hiding">
                                <li></li>
                                <li>ただいま<br>準備中です</li>
                                <li></li>
                            </ul>
                            <img class="hone_0 hiding" src="runtime/image1.jpg" loading="lazy">
                            <img class="hone_1 hiding" src="runtime/image2.jpg" loading="lazy">
                            <img class="hone_2 hiding" src="image3.jpg" loading="lazy">
                            <img class="hone_3 hiding" src="image4.jpg" loading="lazy">
                            <img class="hone_4 hiding" src="image5.jpg" loading="lazy">
                            <img class="hone_5 hiding" src="image6.jpg" loading="lazy">
                            <p class="note">※プライバシー保護のため人物は棒人形CG変換されます</p>
                            <div class="grfwend hiding" id="grfwend_ginza_n_ch">
                                <p>歩行者数の傾向＜時間・土日＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfweek hiding" id="grfweek_ginza_n_ch">
                                <p>歩行者数の傾向＜時間・月〜金＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfdow hiding" id="grfdow_ginza_n_ch">
                                <p>歩行者数の傾向＜曜日別＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                        </section>
                        <section id="type_d" class="box hiding">
                            <h3 class="pc">type_d カメラ設置場所</h3>
                            <h3 class="mobile">type_d カメラ設置場所</h3>
                            <ul class="density_low hiding">
                                <li><img src="images/density_low_man.png"></li>
                                <li>ソーシャルディスタンスは<br>確保できています</li>
                            </ul>
                            <ul class="density_mid hiding">
                                <li><img src="images/density_mid.png"></li>
                                <li>ソーシャルディスタンスに<br>ご留意が必要です</li>
                            </ul>
                            <ul class="density_high hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>混んでおります</li>
                                <li>ソーシャルディスタンスを<br>確保してください</li>
                            </ul>
                            <ul class="lock_down hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>入場制限中です</li>
                                <li></li>
                            </ul>
                            <img class="hone_0 hiding" src="runtime/image1.jpg" loading="lazy">
                            <img class="hone_1 hiding" src="runtime/image2.jpg" loading="lazy">
                            <img class="hone_2 hiding" src="image3.jpg" loading="lazy">
                            <img class="hone_3 hiding" src="image4.jpg" loading="lazy">
                            <img class="hone_4 hiding" src="image5.jpg" loading="lazy">
                            <img class="hone_5 hiding" src="image6.jpg" loading="lazy">
                            <p class="note">※プライバシー保護のため人物は棒人形CG変換されます</p>
                            <div class="grfwend hiding" id="grfwend_ginza_n_ib">
                                <p>歩行者数の傾向＜時間・土日＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfweek hiding" id="grfweek_ginza_n_ib">
                                <p>歩行者数の傾向＜時間・月〜金＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfdow hiding" id="grfdow_ginza_n_ib">
                                <p>歩行者数の傾向＜曜日別＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                        </section>
                        <section id="type_e" class="box hiding">
                            <h3 class="pc">type_e カメラ設置場所</h3>
                            <h3 class="mobile">type_e カメラ設置場所</h3>
                            <ul class="density_low" class="hiding">
                                <li><img src="images/density_low_man.png"></li>
                                <li>ソーシャルディスタンスは<br>確保できています</li>
                            </ul>
                            <ul class="density_mid hiding">
                                <li><img src="images/density_mid.png"></li>
                                <li>ソーシャルディスタンスに<br>ご留意が必要です</li>
                            </ul>
                            <ul class="density_high hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>混んでおります</li>
                                <li>ソーシャルディスタンスを<br>確保してください</li>
                            </ul>
                            <ul class="lock_down hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>入場制限中です</li>
                                <li></li>
                            </ul>
                            <ul class="closed hiding">
                                <li></li>
                                <li>ただいま<br>準備中です</li>
                                <li></li>
                            </ul>
                            <img class="hone_0 hiding" src="runtime/image1.jpg" loading="lazy">
                            <img class="hone_1 hiding" src="runtime/image2.jpg" loading="lazy">
                            <img class="hone_2 hiding" src="image3.jpg" loading="lazy">
                            <img class="hone_3 hiding" src="image4.jpg" loading="lazy">
                            <img class="hone_4 hiding" src="image5.jpg" loading="lazy">
                            <img class="hone_5 hiding" src="image6.jpg" loading="lazy">
                            <p class="note">※プライバシー保護のため人物は棒人形CG変換されます</p>
                            <div class="grfwend hiding" id="grfwend_arcade">
                                <p>歩行者数の傾向＜時間・土日＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfweek hiding" id="grfweek_arcade">
                                <p>歩行者数の傾向＜時間・月〜金＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfdow hiding" id="grfdow_arcade">
                                <p>歩行者数の傾向＜曜日別＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                        </section>
                        <section id="type_f" class="box hiding">
                            <h3 class="pc">type_f カメラ設置場所</h3>
                            <h3 class="mobile">type_f カメラ設置場所</h3>
                            <ul class="density_low hiding">
                                <li><img src="images/density_low_man.png"></li>
                                <li>ソーシャルディスタンスは<br>確保できています</li>
                            </ul>
                            <ul class="density_mid hiding">
                                <li><img src="images/density_mid.png"></li>
                                <li>ソーシャルディスタンスに<br>ご留意が必要です</li>
                            </ul>
                            <ul class="density_high hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>混んでおります</li>
                                <li>ソーシャルディスタンスを<br>確保してください</li>
                            </ul>
                            <ul class="lock_down hiding">
                                <li><img src="images/density_high.png"></li>
                                <li>入場制限中です</li>
                                <li></li>
                            </ul>
                            <ul class="closed hiding">
                                <li></li>
                                <li>ただいま<br>準備中です</li>
                                <li></li>
                            </ul>
                            <img class="hone_0 hiding" src="runtime/image1.jpg" loading="lazy">
                            <img class="hone_1 hiding" src="runtime/image2.jpg" loading="lazy">
                            <img class="hone_2 hiding" src="image3.jpg" loading="lazy">
                            <img class="hone_3 hiding" src="image4.jpg" loading="lazy">
                            <img class="hone_4 hiding" src="image5.jpg" loading="lazy">
                            <img class="hone_5 hiding" src="image6.jpg" loading="lazy">
                            <p class="note">※プライバシー保護のため人物は棒人形CG変換されます</p>
                            <div class="grfwend hiding" id="grfwend_station">
                                <p>歩行者数の傾向＜時間・土日＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfweek hiding" id="grfweek_station">
                                <p>歩行者数の傾向＜時間・月〜金＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                            <div class="grfdow hiding" id="grfdow_station">
                                <p>歩行者数の傾向＜曜日別＞</p>
                                <div class="graph_sheet"></div>
                                <div class="cong_hi"></div>
                                <div class="cong_mid"></div>
                                <div class="cong_low"></div>
                                <dl class="container"></dl>
                            </div>
                        </section>
                    </section>
                    <section id="charts" class="box">
                        <div class="graph-day-picker" aria-label="曜日の選択">
                            <label class="custom-radio">
                                <input type="radio" name="day" value="1" class="custom-radio-input" id="mon">
                                <span class="custom-radio-mark"></span>
                                <span>月</span>
                            </label>
                            <label class="custom-radio">
                                <input type="radio" name="day" value="2" class="custom-radio-input" id="tue">
                                <span class="custom-radio-mark"></span>
                                <span>火</span>
                            </label>
                            <label class="custom-radio">
                                <input type="radio" name="day" value="3" class="custom-radio-input" id="wed">
                                <span class="custom-radio-mark"></span>
                                <span>水</span>
                            </label>
                            <label class="custom-radio">
                                <input type="radio" name="day" value="4" class="custom-radio-input" id="thu">
                                <span class="custom-radio-mark"></span>
                                <span>木</span>
                            </label>
                            <label class="custom-radio">
                                <input type="radio" name="day" value="5" class="custom-radio-input" id="fri">
                                <span class="custom-radio-mark"></span>
                                <span>金</span>
                            </label>
                            <label class="custom-radio">
                                <input type="radio" name="day" value="6" class="custom-radio-input" id="sat">
                                <span class="custom-radio-mark"></span>
                                <span>土</span>
                            </label>
                            <label class="custom-radio">
                                <input type="radio" name="day" value="0" class="custom-radio-input" id="sun">
                                <span class="custom-radio-mark"></span>
                                <span>日</span>
                            </label>
                        </div>
                        <div id="graph_container">
                            <canvas id="graph"></canvas>
                        </div>
                    </section>
                    <section id="weather_info" class="box weather-panel hiding" aria-label="天気">
                        <div class="wx-card">
                            <div class="wx-main">
                                <div class="wx-left">
                                    <p class="wx-place" id="wx_place">—</p>
                                    <p class="wx-temp-line"><span id="wx_temp">—</span><span class="wx-deg">°</span></p>
                                </div>
                                <div class="wx-right">
                                    <div class="wx-sky-row">
                                        <span id="wx_sky_icon" class="wx-sky-icon" aria-hidden="true"></span>
                                        <span id="wx_sky_text" class="wx-sky-text">読み込み中…</span>
                                    </div>
                                    <p class="wx-minmax">
                                        <span class="wx-mm-label" id="wx_max_label">今日最高</span><span id="wx_max" class="wx-mm-val">—</span>
                                        <span class="wx-mm-label" id="wx_min_label">最低</span><span id="wx_min" class="wx-mm-val">—</span>
                                    </p>
                                </div>
                            </div>
                            <p id="wx_sky_detail" class="wx-sky-detail" hidden></p>
                            <div class="wx-hourly" id="wx_hourly" role="list"></div>
                            <p id="weather_attribution" class="wx-note">※天気：気象庁データ</p>
                        </div>
                    </section><br>
                </section>
                <section class="sheet holiday hiding">
                    <h1 id="client"><p><span class="store-name">デモ施設</span></p></h1>
                    <h2 id="place" style="clear:both;">デモ店 混雑状況</h2>
                    <p class="present_time">更　新　中</p>
                    <div>
                        <ul class="holiday">
                            <li></li>
                            <li style="color:yellow;">本日<br>システム休止中です</li>
                            <li>
                            <p style="margin-top:0.8rem;">システム稼働時間</p>
                            <dl>
                                <dt>平　日</dt><dd>0:00 〜 24:00</dd>
                                <dt>土曜日</dt><dd>0:00 〜 24:00</dd>
                                <dt>日・祝</dt><dd>0:00 〜 24:00</dd>
                                <dt>水曜日</dt><dd>休館</dd>
                            </dl>
                            </li>
                        </ul>
                    </div>
                </section>
                <footer>crowd-level-web demo</footer>
            </section>
        </body>
    </html>
