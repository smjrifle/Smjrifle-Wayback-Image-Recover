jQuery(document).ready(function($) {
    console.log('Smjrifle Wayback Image Recover: Script Loaded');

    let imagesToProcess = [];
    let currentIndex = 0;
    let isStopped = false;

    // Load initial stats and list from PHP
    let stats = swir_ajax.stats || {
        total: 0,
        recovered: 0,
        skipped: 0,
        failed: 0
    };

    const $startBtn = $('#swir-start-scan');
    const $libraryBtn = $('#swir-scan-library');
    const $stopBtn = $('#swir-stop-scan');
    const $clearBtn = $('#swir-clear-results');
    const $progressContainer = $('#swir-progress-container');
    const $progressFill = $('#swir-progress-fill');
    const $statusText = $('#swir-status-text');
    const $log = $('#swir-log');
    const $resultsContainer = $('.swir-results-container');

    $(document).on('click', '#swir-scan-library', function() {
        isStopped = false;
        stats = { total: 0, recovered: 0, skipped: 0, failed: 0 };
        updateStatsUI();
        $('#swir-list-success, #swir-list-failed').empty();
        
        $('#swir-scan-library').prop('disabled', true);
        $('#swir-start-scan').prop('disabled', true);
        $stopBtn.show();
        $progressContainer.show();
        $log.empty();
        addLog('Scanning Media Library for broken images...', 'info');

        $.ajax({
            url: swir_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'swir_fetch_media_library',
                nonce: swir_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    imagesToProcess = response.data;
                    currentIndex = 0;
                    stats.total = imagesToProcess.length;
                    updateStatsUI();
                    addLog(`Found ${imagesToProcess.length} broken images in Media Library.`, 'success');
                    processNext();
                } else {
                    addLog('Error: ' + response.data, 'error');
                    resetUI();
                }
            },
            error: function() {
                addLog('Network error fetching Media Library data.', 'error');
                resetUI();
            }
        });
    });

    // Initialize UI with existing stats
    if (stats.total > 0) {
        $progressContainer.show();
        $resultsContainer.show();
        updateStatsUI();
        
        // Populate existing failed list
        if (swir_ajax.failed_list) {
            Object.values(swir_ajax.failed_list).forEach(item => {
                addResult(item, 'failed', '');
            });
        }
    }

    function updateStatsUI() {
        $('#swir-stat-total').text(stats.total);
        $('#swir-stat-recovered').text(stats.recovered);
        $('#swir-stat-skipped').text(stats.skipped);
        $('#swir-stat-failed').text(stats.failed);
        
        $('#swir-count-success').text(stats.recovered);
        $('#swir-count-failed').text(stats.failed);
    }

    function addLog(message, type = 'info') {
        const timestamp = new Date().toLocaleTimeString();
        const $entry = $('<div class="swir-log-entry"></div>')
            .addClass(type)
            .text(`[${timestamp}] ${message}`);
        $log.prepend($entry);
    }

    function addResult(image, status, message) {
        $resultsContainer.show();
        const $list = status === 'failed' ? $('#swir-list-failed') : $('#swir-list-success');
        const $item = $(`
            <li class="swir-result-item ${status}">
                <span class="url">${image.url.split('/').pop()}</span>
                ${status === 'failed' ? `<button class="swir-retry-btn" data-url="${image.url}" data-timestamp="${image.timestamp}">Manual Retry</button>` : ''}
            </li>
        `);
        $list.prepend($item);
    }

    // Tab Switching
    $('.swir-tab').on('click', function() {
        $('.swir-tab').removeClass('active');
        $(this).addClass('active');
        const tab = $(this).data('tab');
        $('.swir-tab-content').removeClass('active');
        $(`#swir-tab-${tab}`).addClass('active');
    });

    // Manual Retry
    $(document).on('click', '.swir-retry-btn', function() {
        const $btn = $(this);
        const url = $btn.data('url');
        const timestamp = $btn.data('timestamp');
        
        $btn.prop('disabled', true).text('Retrying...');
        
        $.ajax({
            url: swir_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'swir_recover_image',
                nonce: swir_ajax.nonce,
                image_url: url,
                timestamp: timestamp
            },
            success: function(response) {
                if (response.success && response.data.status !== 'failed') {
                    $btn.closest('.swir-result-item').remove();
                    stats.failed--;
                    stats.recovered++;
                    updateStatsUI();
                    addResult({url: url, timestamp: timestamp}, 'recovered', response.data.message);
                    addLog('Manual retry success: ' + url.split('/').pop(), 'success');
                } else {
                    $btn.prop('disabled', false).text('Manual Retry');
                    addLog('Manual retry failed: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Manual Retry');
                addLog('Network error during manual retry.', 'error');
            }
        });
    });

    // Single Fetch from Media Library
    $(document).on('click', '.swir-fetch-single', function(e) {
        e.preventDefault();
        const $btn = $(this);
        const attachmentId = $btn.data('id');
        
        if (!confirm('Fetch original file from Wayback Machine? This will overwrite the local file.')) return;
        
        const originalText = $btn.text();
        $btn.prop('disabled', true).text('Fetching...');
        
        $.ajax({
            url: swir_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'swir_fetch_single',
                nonce: swir_ajax.nonce,
                attachment_id: attachmentId
            },
            success: function(response) {
                if (response.success) {
                    alert(response.data);
                    location.reload(); // Reload to show new image/thumbnails
                } else {
                    alert('Error: ' + response.data);
                    $btn.prop('disabled', false).text(originalText);
                }
            },
            error: function() {
                alert('Network error while fetching single image.');
                $btn.prop('disabled', false).text(originalText);
            }
        });
    });

    $clearBtn.on('click', function() {
        if (!confirm('Are you sure you want to clear all stats and the failed list?')) return;
        
        $.ajax({
            url: swir_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'swir_clear_results',
                nonce: swir_ajax.nonce
            },
            success: function() {
                stats = { total: 0, recovered: 0, skipped: 0, failed: 0 };
                updateStatsUI();
                $('#swir-list-success, #swir-list-failed').empty();
                $resultsContainer.hide();
                $progressContainer.hide();
                addLog('All results cleared from database.', 'info');
            }
        });
    });

    $startBtn.on('click', function() {
        isStopped = false;
        
        // Clear previous results before starting new scan
        $.ajax({
            url: swir_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'swir_clear_results',
                nonce: swir_ajax.nonce
            },
            success: function() {
                stats = { total: 0, recovered: 0, skipped: 0, failed: 0 };
                updateStatsUI();
                $('#swir-list-success, #swir-list-failed').empty();
                
                $startBtn.prop('disabled', true);
                $stopBtn.show();
                $progressContainer.show();
                $log.empty();
                addLog('Starting CDX fetch from Wayback Machine...', 'info');

                $.ajax({
                    url: swir_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'swir_fetch_cdx',
                        nonce: swir_ajax.nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            imagesToProcess = response.data;
                            currentIndex = 0;
                            stats.total = imagesToProcess.length;
                            updateStatsUI();
                            addLog(`Found ${imagesToProcess.length} images to check.`, 'success');
                            processNext();
                        } else {
                            addLog('Error: ' + response.data, 'error');
                            resetUI();
                        }
                    },
                    error: function(xhr, status, error) {
                        addLog(`Network error fetching CDX data: ${status} ${error}. Status code: ${xhr.status}`, 'error');
                        if (xhr.responseText) {
                            console.log('Response:', xhr.responseText);
                        }
                        resetUI();
                    }
                });
            }
        });
    });

    $stopBtn.on('click', function() {
        isStopped = true;
        addLog('Stopping process...', 'info');
        $stopBtn.prop('disabled', true);
    });

    function processNext() {
        if (isStopped) {
            addLog('Process stopped by user.', 'info');
            resetUI();
            return;
        }

        if (currentIndex >= imagesToProcess.length) {
            addLog('Recovery complete!', 'success');
            $statusText.text('Complete!');
            resetUI();
            return;
        }

        const image = imagesToProcess[currentIndex];
        const progress = ((currentIndex + 1) / imagesToProcess.length) * 100;
        
        $progressFill.css('width', progress + '%');
        $statusText.text(`Processing ${currentIndex + 1} of ${imagesToProcess.length}...`);

        $.ajax({
            url: swir_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'swir_recover_image',
                nonce: swir_ajax.nonce,
                image_url: image.url,
                timestamp: image.timestamp,
                is_library: image.is_library || false,
                attachment_id: image.attachment_id || null
            },
            success: function(response) {
                if (response.success) {
                    const status = response.data.status;
                    if (status === 'recovered') {
                        stats.recovered++;
                        addResult(image, 'success', response.data.message);
                        addLog(response.data.message, 'success');
                    } else {
                        stats.skipped++;
                        addLog(response.data.message, 'skip');
                    }
                } else {
                    stats.failed++;
                    addResult(image, 'failed', response.data);
                    addLog('Failed: ' + image.url.split('/').pop() + ' - ' + response.data, 'error');
                }
                
                updateStatsUI();
                currentIndex++;
                setTimeout(processNext, 1500);
            },
            error: function() {
                stats.failed++;
                addResult(image, 'failed', 'Network error');
                updateStatsUI();
                addLog('Network error processing image: ' + image.url, 'error');
                currentIndex++;
                setTimeout(processNext, 1500);
            }
        });
    }

    function resetUI() {
        $startBtn.prop('disabled', false);
        $libraryBtn.prop('disabled', false);
        $stopBtn.hide().prop('disabled', false);
    }
});
