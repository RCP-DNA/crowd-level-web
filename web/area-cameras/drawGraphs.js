//曜日別のグラフを表示するために、データを取得して、グラフを生成するスクリプトファイル

	// カスタムプラグインの定義
	const plugin = {
		id: 'customCanvasBackgroundColor',
		beforeDraw: (chart, args, options) => {
			const {ctx} = chart;
			ctx.save();
			ctx.globalCompositeOperation = 'destination-over';
			ctx.fillStyle = options.color || '#99ffff';
			ctx.fillRect(0, 0, chart.width, chart.height);
			ctx.restore();
		}
	};

	// プラグインをChart.jsに登録
	Chart.register(plugin);

	// デフォルトのプロパティを設定
	Chart.defaults.backgroundColor = '#fff';
	Chart.defaults.borderColor = '#fff';
	Chart.defaults.color = '#fff';
	const AREA_CAM_GRAPH_BAR_COLOR = 'rgba(255, 255, 255, 0.5)';
	const AREA_CAM_GRAPH_CURRENT_HOUR_COLOR = '#0066b3';

	function areaCamTokyoGraphTime() {
		const parts = new Intl.DateTimeFormat('en-US', {
			timeZone: 'Asia/Tokyo', weekday: 'short', hour: '2-digit', hourCycle: 'h23'
		}).formatToParts(new Date());
		const value = (type) => parts.find((part) => part.type === type)?.value;
		const weekdays = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };
		return { day: weekdays[value('weekday')], hour: Number(value('hour')) };
	}

	function areaCamCurrentHourIndex(dayIndex, labels) {
		const now = areaCamTokyoGraphTime();
		if (Number(dayIndex) !== now.day || !Number.isInteger(now.hour)) return -1;
		return labels.findIndex((label) => Number.parseInt(String(label), 10) === now.hour);
	}

	function areaCamCurrentHourColors(dayIndex, labels, activeIndex = areaCamCurrentHourIndex(dayIndex, labels)) {
		return labels.map((_, index) => index === activeIndex ? AREA_CAM_GRAPH_CURRENT_HOUR_COLOR : AREA_CAM_GRAPH_BAR_COLOR);
	}

	function areaCamCurrentHourBorders(dayIndex, labels, activeIndex = areaCamCurrentHourIndex(dayIndex, labels)) {
		return labels.map((_, index) => index === activeIndex ? '#ffffff' : 'transparent');
	}

	function drawGraph(dayIndex) {
		// JSONファイルを読み込む（スナップショットのキャッシュバスト + 毎回ユニーク）
		var grfUrl = './runtime/grf_data.json';
		var bustParts = [];
		if (typeof AREA_CAM_SNAPSHOT_BUST !== 'undefined' && AREA_CAM_SNAPSHOT_BUST) {
			bustParts.push('v=' + encodeURIComponent(AREA_CAM_SNAPSHOT_BUST));
		}
		bustParts.push('_=' + Date.now());
		grfUrl += (grfUrl.indexOf('?') >= 0 ? '&' : '?') + bustParts.join('&');
		$.ajax({
			url: grfUrl,
			dataType: 'json',
			cache: false,
			timeout: 20000
		}).done(function(data) {
			const day_array = ['日','月','火','水','木','金','土'];//曜日配列
	
			// 曜日ごとにグラフを作成
	
			const graphData = data[`w${dayIndex}`].map(d => d[1]); // 人数のデータを取得
			const labels = data[`w${dayIndex}`].map(d => d[0]); // 時間帯のデータを取得
	
			const ctx = document.getElementById(`graph`).getContext('2d');
				
			// 既存のグラフがあれば破棄
			if (window.myChart instanceof Chart) {
				window.myChart.destroy();
			}
				
			
			const activeIndex = areaCamCurrentHourIndex(dayIndex, labels);
			window.myChart = new Chart(ctx, {
					type: 'bar',
					data: {
						labels: labels, // 横軸
						datasets: [{
							label: `${day_array[dayIndex]}曜日`,//legend(凡例)に表示されるテキスト
							data: graphData, // 縦軸
							backgroundColor: areaCamCurrentHourColors(dayIndex, labels, activeIndex),
							borderColor: areaCamCurrentHourBorders(dayIndex, labels, activeIndex),
							borderWidth: labels.map((_, index) => index === activeIndex ? 2 : 0)
						}]
					},
					options: {
						// 高さは #graph_container の CSS で制御
						responsive: true,
						maintainAspectRatio: false,
						layout: {
							// 斜めX軸ラベル分の下余白
							padding: { top: 4, right: 8, bottom: 8, left: 4 }
						},
						scales: {
							y: {
								min: 0,
								// 店舗表示用: 0〜50%レンジ
								max: 50,
								beginAtZero: true,
								grace: 0,
								bounds: 'ticks',
								grid: {
									color: 'rgba(255, 255, 255, 0.3)',
									borderColor: 'rgba(255, 255, 255, 0.3)',
									borderWidth: 0.1,
									tickWidth: 0.1,
									tickLength: 5,
								},
								ticks: {
									// 0,10,20,30,40,50 を間引きせず出す
									stepSize: 10,
									autoSkip: false,
									maxTicksLimit: 6,
									count: 6,
									font: {
										// スマホ/タブは従来どおり。大画面(店舗)だけ拡大
										size: function() {
											var vw = window.innerWidth || 1024;
											if (vw < 640) return 14;   // スマホ: 以前のベスト相当
											if (vw < 1025) return 16;  // タブレット
											if (vw < 1600) return 20;  // PC
											return 26;                 // 横型大画面
										}
									}
								},
								title: {
									display: false,
									text: '%',
									font:{ size:10 },
								}
							},//y
							x: {
								grid: {
									color: 'rgba(255, 255, 255, 0.1)',
									borderColor: 'rgba(255, 255, 255, 0.3)',
									borderWidth: 0.1,
									tickWidth: 0.1,
									tickLength: 5,
								},
								ticks: {
									// 毎時表示・常時45°（本番相当の重なり回避）。
									// 以前は幅>=1025で rotation=0 固定しており横並びで潰れていた。
									autoSkip: false,
									maxTicksLimit: 24,
									maxRotation: 45,
									minRotation: 45,
									font: {
										size: function() {
											var vw = window.innerWidth || 1024;
											if (vw < 640) return 12;   // 斜め時は少し抑える
											if (vw < 1025) return 13;
											if (vw < 1600) return 15;
											return 18;
										}
									},
									callback: function(value, index, values) {
										// category 軸では value が index になることがある
										var label = value;
										if (this && typeof this.getLabelForValue === 'function') {
											try { label = this.getLabelForValue(value); } catch (e) {}
										}
										return String(label) + '時';
									}
								},
								title: {
									display: false,
									text: '時間',
									font:{ size:10 },
								}
							}//x
						},//scales
						plugins: {
							customCanvasBackgroundColor: {
								color: 'rgba(0, 130, 207, 1.0)',
							},
							title: {
								display: true,
								text: `${day_array[dayIndex]}曜日の状況(%)`,
								font: {
									size: function() {
										var vw = window.innerWidth || 1024;
										if (vw < 640) return 16;   // スマホ: 以前のベスト相当
										if (vw < 1025) return 18;  // タブレット
										if (vw < 1600) return 26;  // PC
										return 34;                 // 横型大画面
									},
									weight: 'normal',
								},
								padding: { top: 4, bottom: 8 },
								color: '#ffffff',
							},
							legend: {
								display: false  // これで凡例を非表示にする
							},
							tooltip: {
								callbacks: {
									title: function(context) {
										return `${day_array[dayIndex]}曜`+ context[0].label + '時'; // 「時」を追加
									},
									label: function(context) {
										var label = context.dataset.label || '';
										if (label) {
											label = '混雑度';
										}
										if (context.parsed.y !== null) {
											label += context.parsed.y;
										}
										return label + '％'; // 「％」を追加
									}
								},
								bodyFont: {
									size: 22  // 本文のフォントサイズを18に設定
								},
								titleFont: {
									size: 22  // タイトルのフォントサイズを22に設定
								},
								footerFont: {
									size: 22  // フッターのフォントサイズを16に設定
								},
								backgroundColor: 'rgba(0, 0, 0, 0.5)',  // 背景色を黒に設定
							},
						},//plugins
					}//option
				});//window.myChart = new Chart(ctx, { close
	
		}).fail(function(jqxhr, textStatus, error) {
		// 失敗時の処理
			var err = textStatus + ", " + error;
			console.log(jqxhr);
			console.log("getJSON Request for grf_data.json Failed: " + err);
		});//$.getJSON close
	}

	// この関数はページの読み込みが完了したとき、またはラジオボタンが変更されたときに呼び出されます。
	function updateGraph() {
		const selectedDay = document.querySelector('input[name="day"]:checked').value;
		drawGraph(selectedDay);
	}

	// ページの読み込みが完了したらグラフを描画
	window.addEventListener('load', function() {
	// 現在の曜日を取得
		const currentDay = areaCamTokyoGraphTime().day;

		// 現在の曜日に対応するラジオボタンを選択
		document.querySelector(`input[name="day"][value="${currentDay}"]`).checked = true;
		
		// 初めてのグラフ描画
		drawGraph(currentDay);
		
		// ラジオボタンが変更されたらグラフを更新
		document.querySelectorAll('input[name="day"]').forEach(function(radio) {
			radio.addEventListener('change', updateGraph);
		});
		
		// ウィンドウサイズが変更されたらグラフを更新
		window.addEventListener('resize', function() {
			// 現在選択されている曜日を取得
			const selectedDay = document.querySelector('input[name="day"]:checked').value;
			
			// グラフを更新
			drawGraph(selectedDay);
	});

	});
