/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

$('#table_cmd').sortable({
    axis: 'y',
    cursor: 'move',
    items: '.cmd',
    placeholder: 'ui-state-highlight',
    tolerance: 'intersect',
    forcePlaceholderSize: true
});

/**
 * Load the interactive My GEELY widget preview inside the plugin's vehicle screen.
 *
 * @param {Object} _eqLogic
 */
function printEqLogic(_eqLogic) {
    var $host = $('#geelyconnect_live_widget_host');
    if (!$host.length || !_eqLogic || !_eqLogic.id) {
        return;
    }
    $host.html('<div style="padding:20px;color:#94a3b8;"><i class="fas fa-spinner fa-spin"></i> {{Loading My GEELY view...}}</div>');
    $.ajax({
        type: 'POST',
        url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
        data: {
            action: 'getVehicleWidget',
            eqLogic_id: _eqLogic.id
        },
        dataType: 'json',
        global: false,
        success: function (data) {
            if (data && data.state === 'ok' && data.result && data.result.html) {
                $host.html(data.result.html);
                $host.find('.geely-widget-root').css({
                    width: '100%',
                    maxWidth: '390px',
                    height: '570px',
                    margin: '0 auto'
                });
            } else {
                $host.html('<div class="alert alert-warning" style="width:100%;max-width:390px;">{{Enable the vehicle and save to preview the My GEELY screen.}}</div>');
            }
        },
        error: function () {
            $host.html('<div class="alert alert-danger" style="width:100%;max-width:390px;">{{Could not load vehicle screen preview.}}</div>');
        }
    });
}

/**
 * Trigger vehicle discovery and telemetry sync via the authenticated AJAX endpoint.
 */
$('#bt_syncGeelyVehicles').off('click').on('click', function () {
    $.ajax({
        type: 'POST',
        url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
        data: {
            action: 'syncVehicles'
        },
        dataType: 'json',
        error: function (request, status, error) {
            handleAjaxError(request, status, error);
        },
        success: function (data) {
            if (data.state !== 'ok') {
                $('#div_alert').showAlert({message: data.result, level: 'danger'});
                return;
            }
            $('#div_alert').showAlert({message: '{{Vehicle synchronization triggered. Reloading...}}', level: 'success'});
            setTimeout(function () {
                window.location.reload();
            }, 1500);
        }
    });
});

/**
 * Render each command row in the Commands tab table, grouping Info commands
 * (blue accent) above linked Action commands (amber accent).
 *
 * @param {Object} _cmd
 */
function addCmdToTable(_cmd) {
    if (!isset(_cmd)) {
        _cmd = {configuration: {}};
    }
    if (!isset(_cmd.configuration)) {
        _cmd.configuration = {};
    }

    var isAction = (init(_cmd.type) === 'action');
    var borderStyle = isAction ? 'border-left: 3px solid #f59e0b;' : 'border-left: 3px solid #38bdf8;';

    var tr = '<tr class="cmd" data-cmd_id="' + init(_cmd.id) + '" style="' + borderStyle + '">';
    tr += '<td class="hidden-xs"><span class="cmdAttr" data-l1key="id"></span></td>';
    tr += '<td>';
    tr += '<div class="input-group">';
    tr += '<input class="cmdAttr form-control input-sm roundedLeft" data-l1key="name" placeholder="{{Command name}}">';
    tr += '<span class="input-group-btn"><a class="cmdAction btn btn-sm btn-default" data-l1key="chooseIcon" title="{{Choose icon}}"><i class="fas fa-icons"></i></a></span>';
    tr += '<span class="cmdAttr input-group-addon roundedRight" data-l1key="display" data-l2key="icon" style="font-size:19px;padding:0 5px 0 0!important;"></span>';
    tr += '</div>';
    tr += '</td>';
    tr += '<td>';
    tr += '<span class="type" type="' + init(_cmd.type) + '" style="display:none;">' + jeedom.cmd.availableType() + '</span>';
    tr += '<span class="subType" subType="' + init(_cmd.subType) + '"></span>';
    tr += '</td>';
    tr += '<td>';
    if (isAction) {
        tr += '<select class="cmdAttr form-control input-sm" data-l1key="value" title="{{Linked Info command}}"><option value="">{{None}}</option></select>';
    } else {
        tr += '<span class="cmdAttr" data-l1key="htmlstate"></span>';
    }
    tr += '</td>';
    tr += '<td>';
    tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked/>{{Visible}}</label> ';
    if (!isAction) {
        tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized" checked/>{{Historize}}</label> ';
        tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="display" data-l2key="invertBinary"/>{{Invert}}</label>';
    } else {
        tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="configuration" data-l2key="actionConfirm"/>{{Confirm}}</label>';
    }
    tr += '</td>';
    tr += '<td>';
    if (is_numeric(_cmd.id)) {
        tr += '<a class="btn btn-default btn-xs cmdAction" data-action="configure"><i class="fas fa-cogs"></i></a> ';
        if (isAction) {
            tr += '<a class="btn btn-success btn-xs cmdAction" data-action="test"><i class="fas fa-rss"></i> {{Test}}</a> ';
        }
    }
    tr += '<i class="fas fa-minus-circle pull-right cmdAction cursor" data-action="remove" title="{{Delete command}}"></i>';
    tr += '</td>';
    tr += '</tr>';

    $('#table_cmd tbody').append(tr);
    var $tr = $('#table_cmd tbody tr').last();
    jeedom.eqLogic.buildSelectCmd({
        id: $('.eqLogicAttr[data-l1key=id]').value(),
        filter: {type: 'info'},
        error: function (error) {
            $('#div_alert').showAlert({message: error.message, level: 'danger'});
        },
        success: function (result) {
            $tr.find('.cmdAttr[data-l1key=value]').append(result);
            $tr.setValues(_cmd, '.cmdAttr');
            if (isset(_cmd.type)) {
                $tr.find('.cmdAttr[data-l1key=type]').value(init(_cmd.type));
            }
            jeedom.cmd.changeType($tr, init(_cmd.subType));
        }
    });
}
