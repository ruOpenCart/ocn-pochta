<?php
$_['entry_pvz'] = 'Partner pickup points';
$_['entry_locker'] = 'Parcel lockers';
$_['text_points_disabled'] = 'Do not offer';
$_['text_delivery_plus'] = 'Delivery Plus';
$_['help_points'] = 'Select the contracted product for each point type. Directory and rate access, OCN_POCHTA_TOKEN and OCN_POCHTA_KEY are required. Registration needs prepayment and the recipient phone number. Unavailable rates are hidden.';
$_['text_shipments'] = 'Russian Post dispatch';
$_['text_shipment_help'] = 'Prepaid orders only. Cash on delivery is blocked. Main store only, for orders with saved parcel details. Verify contents, address, weight, value and permission to share data. Set OCN_POCHTA_TOKEN, OCN_POCHTA_KEY and a unique OCN_POCHTA_PREFIX on the server.';
$_['entry_order_id'] = 'OpenCart order ID';
$_['button_register'] = 'Register shipment';
$_['button_track'] = 'Refresh status';
$_['button_pdf'] = 'PDF label';
$_['button_cancel_shipment'] = 'Cancel before batching';
$_['confirm_registration'] = 'Payment has been received. No cash on delivery will be collected. Recipient, address and parcel details will be sent to Russian Post. I tested this on a staging store and understand the consequences. Register shipment for order #';
$_['confirm_cancellation'] = 'The draft will be removed and its label may become invalid. I have an independent backup, tested this on a staging store and understand the consequences. Cancel shipment for order #';
$_['text_cancelled'] = 'Shipment cancelled.';
$_['text_batch'] = 'In batch.';
$_['text_backlog'] = 'In new orders.';
$_['error_shipment'] = 'Operation unconfirmed. Check order details, API access and new orders. Refresh status after a failed registration to avoid duplicates.';

$_['entry_pickup'] = 'Post office selection';
$_['help_pickup'] = 'Poste restante parcels. Requires a contract, directory access and server variables OCN_POCHTA_TOKEN and OCN_POCHTA_KEY. The postcode is sent to the directory.';

// Heading
$_['heading_title']        = 'OCN: Russian Post';

// Text
$_['text_extension']       = 'Extensions';
$_['text_success']         = 'Success: You have modified Russian Post shipping!';
$_['text_edit']            = 'Edit Russian Post shipping';
$_['text_none']            = '--- None ---';
$_['text_all_zones']       = 'All zones';
$_['text_gram']            = 'g';
$_['text_cm']              = 'cm';
$_['text_kind_parcel']     = 'Parcel';
$_['text_kind_first']      = 'First class parcel';
$_['text_kind_ems']        = 'EMS';
$_['text_kind_online']     = 'Online parcel';

// Tab
$_['tab_general']          = 'General';
$_['tab_price']            = 'Price';
$_['tab_parcel']           = 'Parcel';

// Entry
$_['entry_status']         = 'Status';
$_['entry_from']           = 'Postal code of sending';
$_['entry_kinds']          = 'Ways';
$_['entry_declared']       = 'With a declared value';
$_['entry_tax_class']      = 'Tax Class';
$_['entry_geo_zone']       = 'Geo Zone';
$_['entry_sort_order']     = 'Sort Order';
$_['entry_period']         = 'Days of delivery in the name';
$_['entry_markup_percent'] = 'Markup';
$_['entry_markup_fixed']   = 'Added to the price';
$_['entry_free_total']     = 'Free from the total';
$_['entry_weight']         = 'Weight of a product without one';
$_['entry_length']         = 'Length';
$_['entry_width']          = 'Width';
$_['entry_height']         = 'Height';

// Help
$_['help_from']            = 'Postal code of the office the parcels are sent from. It is checked on saving.';
$_['help_kind_parcel']     = 'Ordinary parcel up to 20 kg, to the post office of the buyer.';
$_['help_kind_first']      = 'Faster than an ordinary parcel, carried by air.';
$_['help_kind_ems']        = 'Express delivery by courier to the door.';
$_['help_kind_online']     = 'Tariff for shops with a contract of Russian Post.';
$_['help_declared']        = 'A parcel with a declared value equal to the products of the order: dearer, but Russian Post pays it if the parcel is lost. Without it: an ordinary parcel.';
$_['help_markup']          = 'Russian Post price in rubles with VAT × (1 + markup/100) + the addition, rounded up to a ruble. Both may be negative. A non-positive price hides the rate unless the free shipping threshold is met.';
$_['help_free_total']      = 'Delivery is free from this subtotal (in the default currency). 0: never free.';
$_['help_weight']          = 'Weight of one product that has no weight.';
$_['help_size']            = 'Size of the parcel when not every product of the order has its dimensions. When all have them, the parcel is as long and as wide as the largest product and as high as the products stacked. A large parcel costs more.';

// Error
$_['error_permission']     = 'Warning: You do not have permission to modify Russian Post shipping!';
$_['error_from']           = 'The postal code is six digits!';
$_['error_from_unknown']   = 'Russian Post does not take parcels at this postal code: %s';
$_['error_connection']     = 'The postal code could not be checked, Russian Post did not answer (%s).';
$_['error_number']         = 'Give a number!';
$_['error_weight']         = 'The weight is a whole number of grams above zero!';
$_['error_length']         = 'The length is a whole number of centimetres above zero!';
$_['error_width']          = 'The width is a whole number of centimetres above zero!';
$_['error_height']         = 'The height is a whole number of centimetres above zero!';
$_['tab_version'] = 'Version';
