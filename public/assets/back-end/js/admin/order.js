"use strict";

$(window).on('load',function () {
    $('.js-select2-custom').siblings('.select2-container').addClass('border-0');
    $('.js-select2-custom').siblings('.select2-container').find('.border-0').removeClass('border-0').addClass('border');
});


try {
    let inputElement = document.querySelector('input[name="deliveryman_charge"]');
    if (inputElement) {
        inputElement.addEventListener('wheel', function(event) {
            event.preventDefault();
        });
    }
} catch (e) {
}

$("#filter").change(function() {
    let val = $(this).val();
    if(val === 'admin'){
        $('#seller_id_area').fadeOut();
        $('#seller_id').val('all');
    }else{
        $('#seller_id_area').fadeIn();
        $('#seller_id').val('all');
    }
    if(val === 'seller'){
        $('#seller_id_inhouse').fadeOut();
    }else{
        $('#seller_id_inhouse').fadeIn();
    }
});

$("#date_type").change(function() {
    let val = $(this).val();
    $('#from_div').toggle(val === 'custom_date');
    $('#to_div').toggle(val === 'custom_date');

    if(val === 'custom_date'){
        $('#from_date').attr('required','required');
        $('#to_date').attr('required','required');
        $('.filter-btn').attr('class','filter-btn col-12 text-right');
    }else{
        $('#from_date').val(null).removeAttr('required')
        $('#to_date').val(null).removeAttr('required')
        $('.filter-btn').attr('class','col-sm-6 col-md-3 filter-btn');
    }
}).change();

$("#date_type").on('change', function (event) {
    if (event.originalEvent) {
        $(this).data('picked', 1);
    }
});

$("#delivery_man_list").on('change', function () {
    let dateType = $("#date_type");
    if ($(this).val() && dateType.val() === 'all' && !Number(dateType.data('picked'))) {
        dateType.val('today').change();
    }
});

$('#from_date,#to_date').change(function () {
    let fr = $('#from_date').val();
    let to = $('#to_date').val();
    if(fr != ''){
        $('#to_date').attr('required','required');
    }
    if(to != ''){
        $('#from_date').attr('required','required');
    }
    if (fr != '' && to != '') {
        if (fr > to) {
            $('#from_date').val('');
            $('#to_date').val('');
            toastMagic.error($('#get-date-range-message').data('error'));
        }
    }
})

$("#customer_id_value").on('change', function () {
    $('#customer_id').empty().val($(this).val());
});

var data_example_url = $('#js-data-example-ajax-url').data('url');

$('.js-data-example-ajax').select2({
    placeholder: 'Select your option',
    dropdownParent: $('#offcanvasOrderFilter'),
    ajax: {
        url: data_example_url,
        data: function (params) {
            return {
                q: params.term,
                page: params.page || 1
            };
        },
        processResults: function (data) {
            return {
                results: data
            };
        },
        transport: function (params, success, failure) {
            let $request = $.ajax(params);
            $request.then(function (data) {
                success(data);
            });
            $request.fail(function (jqXHR, textStatus, errorThrown) {
                failure();
            });

            return $request;
        }
    }
});


$(document).ready(function () {
    let delivery_type = $("#delivery-type").data('type');
    if (delivery_type === 'self_delivery') {
        $('.choose_delivery_man').show();
        $('#by_third_party_delivery_service_info').hide();
    } else if (delivery_type === 'third_party_delivery') {
        $('.choose_delivery_man').hide();
        $('#by_third_party_delivery_service_info').show();
    } else {
        $('.choose_delivery_man').hide();
        $('#by_third_party_delivery_service_info').hide();
    }
});

$('.payment-status-alert').on('click',function (){
    toastMagic.info($('#payment-status-alert-message').data('message'));
})

$(".payment-status").on('click', function (e) {
    e.preventDefault();
    let id = $(this).data('id');
    let value = $(this).val();
    Swal.fire({
        title: $("#payment-status-message").data('title'),
        text: $("#payment-status-message").data('message'),
        showCancelButton: true,
        confirmButtonColor: '#377dff',
        cancelButtonColor: '#dd3333',
        confirmButtonText: $("#message-status-confirm-text").data('text'),
        cancelButtonText: $("#message-status-cancel-text").data('text'),
    }).then((result) => {
        if (value == 'paid') {
            value = 'unpaid'
        } else {
            value = 'paid'
        }
        if (result.value) {
            $.ajaxSetup({
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')
                }
            });
            $.ajax({
                url: $("#payment-status-url").data('url'),
                method: 'POST',
                data: {
                    "id": id,
                    "payment_status": value
                },
                success: function (response) {
                    if (response?.status) {
                        toastMagic.success(response?.message);
                    } else {
                        toastMagic.error(response?.message);
                    }

                    setTimeout(() => {
                        location.reload();
                    }, 2500)
                }
            });
        }
    })
});

function getMissingGoodsMessage(missingGoods) {
    const texts = $("#missing-goods-text").data();
    const list = $('<ul class="list-unstyled d-flex flex-column gap-2 mb-3 text-start"></ul>');
    missingGoods.forEach((item) => {
        const quantities = texts.quantities
            .replace(':needed', `${item.needed} ${item.unit_label}`)
            .replace(':available', `${item.available} ${item.unit_label}`);
        list.append($('<li></li>').append($('<strong class="d-block"></strong>').text(item.name), $('<span class="text-danger"></span>').text(quantities)));
    });
    return $('<div></div>').append(list, $('<small></small>').text(texts.subtitle))[0];
}

function selectDeliveryPeriodChip(chip) {
    $('.delivery-period-chip').removeClass('active btn-primary').addClass('btn-outline-primary').attr('aria-pressed', false);
    $(chip).removeClass('btn-outline-primary').addClass('active btn-primary').attr('aria-pressed', true);
}

/** "15:30" as it is saved on the order, "الساعة 3:30 م"; the delivery app writes it the same way. */
function toDeliveryTimeLabel(time) {
    if (!time) {
        return '';
    }
    const [hours, minutes] = time.split(':').map(Number);
    return `الساعة ${hours % 12 || 12}${minutes ? ':' + String(minutes).padStart(2, '0') : ''} ${hours < 12 ? 'ص' : 'م'}`;
}

function fromDeliveryTimeLabel(label) {
    const [, hours, minutes = '00', half] = label.match(/^الساعة (\d{1,2})(?::(\d{2}))? ([صم])$/) ?? [];
    return hours ? `${String(hours % 12 + (half === 'م' ? 12 : 0)).padStart(2, '0')}:${minutes}` : '';
}

function getDeliveryPeriodChoice() {
    const choice = $("#delivery-period-choice").data();
    if (!choice) {
        return {};
    }
    const current = String(choice.current ?? '');
    const chips = $('<div class="d-flex flex-wrap justify-content-center gap-2 mb-3"></div>');
    choice.periods.forEach((period) => {
        const chip = $('<button type="button" class="btn btn-outline-primary delivery-period-chip"></button>');
        chips.append(chip.attr('data-period', period.label).text(`${period.icon} ${period.label}`));
    });
    const specificTime = $('<label class="d-flex flex-wrap align-items-center justify-content-center gap-2 fs-14"></label>')
        .append($('<span></span>').text(`🕒 ${choice.specific}`), $('<input type="time" class="form-control w-auto" id="specific-delivery-time">').attr('value', fromDeliveryTimeLabel(current)));
    return {
        title: choice.title,
        text: '',
        html: $('<div class="p-1"></div>').append(chips, specificTime)[0],
        icon: undefined,
        didOpen: () => selectDeliveryPeriodChip($('.delivery-period-chip').filter((index, chip) => $(chip).data('period') === current)),
        preConfirm: () => ({deliveryPeriod: toDeliveryTimeLabel($("#specific-delivery-time").val()) || $(".delivery-period-chip.active").data('period') || ''}),
    };
}

$(document).on('click', '.delivery-period-chip', function () {
    selectDeliveryPeriodChip($(this).hasClass('active') ? null : this);
    $("#specific-delivery-time").val('');
});

$(document).on('input', '#specific-delivery-time', function () {
    selectDeliveryPeriodChip(null);
});

function updateDeliveryPeriod(deliveryPeriod) {
    const choice = $("#delivery-period-choice");
    $.ajax({
        url: $("#update-delivery-period-url").data('url'),
        method: 'POST',
        headers: {'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')},
        data: {order_id: choice.data('order-id'), delivery_period: deliveryPeriod},
        success: function (response) {
            toastMagic.success(response.message);
            choice.data('current', deliveryPeriod);
            const value = $("#delivery-period-value");
            value.text(deliveryPeriod || value.data('empty'));
        },
        error: function () {
            toastMagic.error($("#message-deliveryman-charge-invalid-text").data('text'));
        }
    });
}

/** Moving an order to packing also asks for the delivery time when it has none yet. */
function addMissingDeliveryPeriodChoice(confirmation) {
    const choice = $("#delivery-period-choice").data();
    if (!choice || choice.current) {
        return confirmation;
    }
    const {html, didOpen, preConfirm} = getDeliveryPeriodChoice();
    const body = $('<div></div>').append(confirmation.html ?? $('<p></p>').text(confirmation.text), $('<hr>'), $('<strong class="d-block mb-3"></strong>').text(choice.title), html);
    return {...confirmation, text: '', html: body[0], didOpen, preConfirm};
}

async function getStatusConfirmation(status) {
    const texts = $("#missing-goods-text").data();
    const confirmation = {
        title: $("#message-status-title-text").data('text'),
        text: $("#message-status-subtitle-text").data('text'),
        confirmButtonText: $("#message-status-confirm-text").data('text'),
        cancelButtonText: $("#message-status-cancel-text").data('text'),
    };
    if (status === 'confirmed') {
        return {...confirmation, ...getDeliveryPeriodChoice()};
    }
    if (status !== 'processing') {
        return confirmation;
    }
    return addMissingDeliveryPeriodChoice(texts ? await getPackingConfirmation(texts, confirmation) : confirmation);
}

async function getPackingConfirmation(texts, confirmation) {
    $("#loading").fadeIn();
    try {
        const response = await $.get({url: texts.url, timeout: 10000});
        if (!response.missing_goods.length) {
            return confirmation;
        }
        return {
            title: texts.title,
            html: getMissingGoodsMessage(response.missing_goods),
            confirmButtonText: texts.confirm,
            cancelButtonText: texts.cancel,
        };
    } catch (error) {
        return {...confirmation, text: texts.failed};
    } finally {
        $("#loading").fadeOut();
    }
}

$("#order_status").on('change', async function (e) {
    let value = $(this).val();
    const confirmation = await getStatusConfirmation(value);
    Swal.fire({
        icon: "warning",
        ...confirmation,
        showCancelButton: true,
        confirmButtonColor: '#377dff',
        cancelButtonColor: '#dd3333',
    }).then((result) => {
        if (!result.isConfirmed) {
            $(this).val($(this).find('option[selected]').val());
        }
        if (result.isConfirmed) {
            $.ajaxSetup({
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')
                }
            });
            $.ajax({
                url: $("#order-status-url").data('url'),
                method: 'POST',
                data: {
                    "id": $(this).data('id'),
                    "order_status": value,
                    "delivery_period": result.value.deliveryPeriod ?? null
                },
                success: function (response) {
                    if (response?.status) {
                        toastMagic.success(response?.message);
                    } else {
                        toastMagic.error(response?.message);
                    }

                    setTimeout(() => {
                        location.reload();
                    }, 2500)
                }
            });
        }
    })
});

$("#choose_delivery_type").on('change', function () {
    let value = $(this).val();
    if (value === 'self_delivery') {
        $('.choose_delivery_man').show();
        $('#by_third_party_delivery_service_info').hide();
    } else if (value === 'third_party_delivery') {
        $('.choose_delivery_man').hide();
        $('#by_third_party_delivery_service_info').show();
        $('#third_party_delivery_service_modal').modal("show");
    } else {
        $('.choose_delivery_man').hide();
        $('#by_third_party_delivery_service_info').hide();
    }

});

$("#addDeliveryMan").on('change', function () {
    let id = $(this).val();
    $.ajax({
        type: "GET",
        url: $("#add-delivery-man-url").data('url') + id,
        data: {
            'order_id': $(this).data('order-id'),
            'delivery_man_id': id
        },
        success: function (data) {
            if (data.status == true) {
                toastMagic.success($("#message-deliveryman-add-success-text").data('text'));
                location.reload();
            } else {
                toastMagic.error($("#message-deliveryman-add-error-text").data('text'));
            }
        },
        error: function () {
            toastMagic.error($("#message-deliveryman-add-invalid-text").data('text'));
        }
    });
});
$('input[name=deliveryman_charge]').on('keyup',function(event) {
    if (event.which === 13) {
        let value = $(this);
        amountDateUpdate(value);
    }
});

$(".deliveryman-charge").on('click', function () {
    let value = $('input[name=deliveryman_charge]');
    amountDateUpdate(value);
});
$('.deliveryman-charge-alert').on('click',function (){
    toastMagic.info($('#deliveryman-charge-alert-message').data('message'))
})

$("#expected_delivery_date").on('change', function () {
    amountDateUpdate(this);
});

function updateScheduledFor(orderId, scheduledFor) {
    $.ajax({
        url: $("#update-scheduled-for-url").data('url'),
        method: 'POST',
        headers: {'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')},
        data: {order_id: orderId, scheduled_for: scheduledFor},
        success: function (response) {
            toastMagic.success(response.message);
            $("#clear-scheduled-for").toggleClass('d-none', !scheduledFor);
        },
        error: function () {
            toastMagic.error($("#message-deliveryman-charge-invalid-text").data('text'));
        }
    });
}

$("#order_governorate").on('change', function () {
    $.ajax({
        url: $("#update-governorate-url").data('url'),
        method: 'POST',
        headers: {'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')},
        data: {order_id: $(this).data('order-id'), governorate: $(this).val()},
        success: function (response) {
            toastMagic.success(response.message);
        },
        error: function () {
            toastMagic.error($("#message-deliveryman-charge-invalid-text").data('text'));
        }
    });
});

$("#change-delivery-period").on('click', function () {
    const choice = $("#delivery-period-choice").data();
    Swal.fire({
        ...getDeliveryPeriodChoice(),
        showCancelButton: true,
        showDenyButton: Boolean(choice.current),
        confirmButtonColor: '#377dff',
        confirmButtonText: choice.save,
        denyButtonText: choice.clear,
        cancelButtonText: $("#message-status-cancel-text").data('text'),
    }).then((result) => {
        if (result.isDenied) {
            updateDeliveryPeriod('');
        } else if (result.isConfirmed && result.value.deliveryPeriod) {
            updateDeliveryPeriod(result.value.deliveryPeriod);
        }
    });
});

$("#scheduled_for").on('change', function () {
    updateScheduledFor($(this).data('order-id'), $(this).val());
});

$("#clear-scheduled-for").on('click', function () {
    $("#scheduled_for").val('');
    updateScheduledFor($("#scheduled_for").data('order-id'), '');
});

function amountDateUpdate(t){
    let field_name = $(t).attr('name');
    let field_val = $(t).val();

    if (!field_val || Number(field_val) <= 0) {
        toastMagic.warning($("#amount-cannot-be-empty-message").data('message'));
        return;
    }
    $.ajaxSetup({
        headers: {
            'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')
        }
    });
    $.ajax({
        url: $("#add-date-update-url").data('url'),
        method: 'POST',
        data: {
            'order_id': $(t).data('order-id'),
            'field_name': field_name,
            'field_val': field_val
        },
        success: function (data) {
            if (data.status == true) {
                toastMagic.success(data.message);
                location.reload();
            } else {
                toastMagic.error($("#message-deliveryman-charge-error-text").data('text'));
            }
        },
        error: function () {
            toastMagic.error($("#message-deliveryman-charge-invalid-text").data('text'));
        }
    });
}

/** shipping address  map */
async function shippingAddressMap() {
    let latitude = $("#shipping-latitude").data('latitude');
    let longitude = $("#shipping-longitude").data('longitude');
    let myLatLng = {
        lat: latitude,
        lng: longitude
    };
    const { Map } = await google.maps.importLibrary("maps");
    const { AdvancedMarkerElement } = await google.maps.importLibrary("marker");
    const map = new google.maps.Map(document.getElementById("location_map_canvas_shipping"), {
        center: {
            lat: latitude,
            lng: longitude
        },
        zoom: 13,
        mapId: 'roadmap'
    });

    var marker = new AdvancedMarkerElement({
        map,
        position: myLatLng,

    });

    marker.setMap(map);
    var geocoder = geocoder = new google.maps.Geocoder();
    google.maps.event.addListener(map, 'click', function (mapsMouseEvent) {
        var coordinates = JSON.stringify(mapsMouseEvent.latLng.toJSON(), null, 2);
        var coordinates = JSON.parse(coordinates);
        var latlng = new google.maps.LatLng(coordinates['lat'], coordinates['lng']);
        marker.position={lat:coordinates['lat'], lng:coordinates['lng']};
        map.panTo(latlng);

        document.getElementById('latitude').value = coordinates['lat'];
        document.getElementById('longitude').value = coordinates['lng'];

        geocoder.geocode({'latLng': latlng}, function (results, status) {
            if (status == google.maps.GeocoderStatus.OK) {
                if (results[1]) {
                    document.getElementById('address').value = results[1].formatted_address;
                    console.log(results[1].formatted_address);
                }
            }
        });
    });

    const input = document.getElementById("pac-input");
    const searchBox = new google.maps.places.SearchBox(input);
    map.controls[google.maps.ControlPosition.TOP_CENTER].push(input);
    map.addListener("bounds_changed", () => {
        searchBox.setBounds(map.getBounds());
    });
    let markers = [];
    searchBox.addListener("places_changed", () => {
        const places = searchBox.getPlaces();

        if (places.length == 0) {
            return;
        }
        markers.forEach((marker) => {
            marker.setMap(null);
        });
        markers = [];
        const bounds = new google.maps.LatLngBounds();
        places.forEach((place) => {
            if (!place.geometry || !place.geometry.location) {
                return;
            }
            var mrkr = new AdvancedMarkerElement({
                map,
                title: place.name,
                position: place.geometry.location,
            });

            google.maps.event.addListener(mrkr, "click", function (event) {
                document.getElementById('latitude').value = this.position.lat();
                document.getElementById('longitude').value = this.position.lng();

            });

            markers.push(mrkr);

            if (place.geometry.viewport) {
                bounds.union(place.geometry.viewport);
            } else {
                bounds.extend(place.geometry.location);
            }
        });
        map.fitBounds(bounds);
    });
};

$(document).on("keydown", "input", function (e) {
    if (e.which == 13) e.preventDefault();
});

/** billing address  map */
async function billingAddressMap() {
    let latitude = $("#billing-latitude").data('latitude');
    let longitude = $("#billing-longitude").data('longitude');
    var myLatLng = {
        lat: latitude,
        lng: longitude
    };
    const { Map } = await google.maps.importLibrary("maps");
    const { AdvancedMarkerElement } = await google.maps.importLibrary("marker");
    const map = new google.maps.Map(document.getElementById("location_map_canvas_billing"), {
        center: {lat: latitude, lng: longitude},
        zoom: 13,
        mapId: 'roadmap'
    });

    var marker = new AdvancedMarkerElement({
        map,
        position: myLatLng,
    });

    marker.setMap(map);
    var geocoder = geocoder = new google.maps.Geocoder();
    google.maps.event.addListener(map, 'click', function (mapsMouseEvent) {
        var coordinates = JSON.stringify(mapsMouseEvent.latLng.toJSON(), null, 2);
        var coordinates = JSON.parse(coordinates);
        var latlng = new google.maps.LatLng(coordinates['lat'], coordinates['lng']);
        marker.position = {lat:coordinates['lat'], lng:coordinates['lng']};
        map.panTo(latlng);

        document.getElementById('billing_latitude').value = coordinates['lat'];
        document.getElementById('billing_longitude').value = coordinates['lng'];

        geocoder.geocode({'latLng': latlng}, function (results, status) {
            if (status == google.maps.GeocoderStatus.OK) {
                if (results[1]) {
                    document.getElementById('billing_address').value = results[1].formatted_address;
                }
            }
        });
    });

    const input = document.getElementById("billing-pac-input");
    const searchBox = new google.maps.places.SearchBox(input);
    map.controls[google.maps.ControlPosition.TOP_CENTER].push(input);
    map.addListener("bounds_changed", () => {
        searchBox.setBounds(map.getBounds());
    });
    let markers = [];
    searchBox.addListener("places_changed", () => {
        const places = searchBox.getPlaces();

        if (places.length == 0) {
            return;
        }
        markers.forEach((marker) => {
            marker.setMap(null);
        });
        markers = [];
        const bounds = new google.maps.LatLngBounds();
        places.forEach((place) => {
            if (!place.geometry || !place.geometry.location) {
                return;
            }
            var mrkr = new AdvancedMarkerElement({
                map,
                title: place.name,
                position: place.geometry.location,
            });

            google.maps.event.addListener(mrkr, "click", function (event) {
                document.getElementById('latitude').value = this.position.lat();
                document.getElementById('longitude').value = this.position.lng();

            });

            markers.push(mrkr);

            if (place.geometry.viewport) {
                // Only geocodes have viewport.
                bounds.union(place.geometry.viewport);
            } else {
                bounds.extend(place.geometry.location);
            }
        });
        map.fitBounds(bounds);
    });
};

$(document).on("keydown", "input", function (e) {
    if (e.which == 13) e.preventDefault();
});

async function locationShowingMap() {
    let latitude = $("#shipping-latitude").data('latitude');
    let longitude = $("#shipping-longitude").data('longitude');
    let myLatLng = {
        lat: latitude,
        lng: longitude
    };
    const { Map } = await google.maps.importLibrary("maps");
    const { AdvancedMarkerElement } = await google.maps.importLibrary("marker");
        const map = new google.maps.Map(document.getElementById("location_map_canvas"), {
            center: {
                lat: latitude,
                lng: longitude
            },
            zoom: 13,
            mapId: 'roadmap'
        });

        var marker = new AdvancedMarkerElement({
            position: myLatLng,
            map: map,
        });

    marker.setMap(map);
    var geocoder = geocoder = new google.maps.Geocoder();
    google.maps.event.addListener(map, 'click', function (mapsMouseEvent) {
        var latlng = new google.maps.LatLng(latitude, longitude);
        marker.position = {lat:latitude,lng:longitude};
        map.panTo(latlng);
    });
}

/*End Show location on map*/

async function mapCallBackFunction() {
    shippingAddressMap();
    billingAddressMap();
    locationShowingMap();
}


$(".readUrl").on('change', function () {
    let input = $(this).val();
    if (input.files && input.files[0]) {
        let reader = new FileReader();
        reader.onload = (e) => {
            let imgData = e.target.result;
            let imgName = input.files[0].name;
            input.setAttribute("data-title", imgName);
        }
        reader.readAsDataURL(input.files[0]);
    }
});

document.addEventListener("DOMContentLoaded", function () {
    const vendorRadio = document.getElementById("inlineRadioVendor");
    const allRadio = document.getElementById("inlineRadioAll");
    const adminRadio = document.getElementById("inlineRadioInhouse");
    const vendorSection = document.querySelector(".vendor-list-dropdown-section");

    if (!vendorRadio || !allRadio || !adminRadio || !vendorSection) {
        return;
    }

    function toggleOrderListVendorSection() {
        if (vendorRadio.checked) {
            vendorSection.classList.remove("d--none");
        } else {
            vendorSection.classList.add("d--none");
        }
    }
    toggleOrderListVendorSection();
    vendorRadio.addEventListener("change", toggleOrderListVendorSection);
    allRadio.addEventListener("change", toggleOrderListVendorSection);
    adminRadio.addEventListener("change", toggleOrderListVendorSection);
});
