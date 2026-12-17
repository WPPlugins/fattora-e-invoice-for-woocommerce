<?php
/**
 * Builds ETA documents from WooCommerce orders.
 *
 * Field names and validation rules follow the ETA SDK:
 * https://sdk.invoicing.eta.gov.eg/types/ and
 * https://sdk.invoicing.eta.gov.eg/main-calculations/
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Document builder and offline validator.
 */
class ETA_EW_Document {

	/**
	 * Wrap a number so it is serialized exactly as formatted.
	 *
	 * @param mixed $value Number.
	 * @return ETA_EW_Json_Number
	 */
	public static function num( $value ) {
		return new ETA_EW_Json_Number( ETA_EW_Json::format_number( (float) $value ) );
	}

	/**
	 * Round money to five decimals, the precision ETA accepts.
	 *
	 * @param mixed $value Amount.
	 * @return float
	 */
	public static function money( $value ) {
		return round( (float) $value, 5 );
	}

	/**
	 * Build an e-invoice document for an order.
	 *
	 * @param WC_Order       $order    Order.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	public static function build_invoice( $order, $settings ) {
		$lines   = self::order_lines( $order, $settings );
		$totals  = self::line_totals( $lines );

		$receiver = self::receiver( $order );

		$doc = array(
			'issuer'                    => self::issuer( $settings ),
			'receiver'                  => $receiver,
			'documentType'              => 'I',
			'documentTypeVersion'       => (string) $settings->get( 'invoice_version' ),
			'dateTimeIssued'            => self::issued_at( $order ),
			'taxpayerActivityCode'      => (string) $settings->get( 'activity_code' ),
			'internalID'                => self::internal_id( $order ),
			'invoiceLines'              => $lines,
			'totalDiscountAmount'       => self::num( $totals['discount'] ),
			'totalSalesAmount'          => self::num( $totals['sales'] ),
			'netAmount'                 => self::num( $totals['net'] ),
			'taxTotals'                 => self::tax_totals( $totals ),
			'totalAmount'               => self::num( $totals['total'] ),
			'extraDiscountAmount'       => self::num( 0 ),
			'totalItemsDiscountAmount'  => self::num( 0 ),
		);

		return $doc;
	}

	/**
	 * Build an e-receipt for an order.
	 *
	 * @param WC_Order        $order    Order.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	public static function build_receipt( $order, $settings ) {
		$lines  = self::receipt_lines( $order, $settings );
		$totals = self::line_totals( $lines, 'receipt' );

		$doc = array(
			'header'                   => array(
				'dateTimeIssued'    => self::issued_at( $order ),
				'receiptNumber'     => (string) $order->get_order_number(),
				'uuid'              => '',
				'previousUUID'      => self::previous_uuid( $settings ),
				'referenceOldUUID'  => '',
				'currency'          => $order->get_currency() ? $order->get_currency() : 'EGP',
				'exchangeRate'      => self::num( 0 ),
			),
			'documentType'             => array(
				'receiptType'  => (string) $settings->get( 'receipt_type' ),
				'typeVersion'  => '1.2',
			),
			'seller'                   => array(
				'rin'                 => (string) $settings->get( 'rin' ),
				'companyTradeName'    => (string) $settings->get( 'company_name' ),
				'branchCode'          => (string) $settings->get( 'branch_id' ),
				'branchAddress'       => self::address( $settings ),
				'deviceSerialNumber'  => (string) $settings->get( 'device_serial' ),
				'activityCode'        => (string) $settings->get( 'activity_code' ),
			),
			'buyer'                    => self::receipt_buyer( $order ),
			'itemData'                 => $lines,
			'totalSales'               => self::num( $totals['sales'] ),
			'totalCommercialDiscount'  => self::num( $totals['discount'] ),
			'totalItemsDiscount'       => self::num( 0 ),
			'netAmount'                => self::num( $totals['net'] ),
			'totalAmount'              => self::num( $totals['total'] ),
			'taxTotals'                => self::tax_totals( $totals, 'receipt' ),
			'paymentMethod'            => self::payment_method( $order ),
		);

		$doc['header']['uuid'] = self::receipt_uuid( $doc );

		return $doc;
	}

	/**
	 * Issuer block for invoices.
	 *
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	public static function issuer( $settings ) {
		return array(
			'address'  => self::address( $settings, true ),
			'type'     => 'B',
			'id'       => (string) $settings->get( 'rin' ),
			'name'     => (string) $settings->get( 'company_name' ),
		);
	}

	/**
	 * Address block.
	 *
	 * @param ETA_EW_Settings $settings Settings.
	 * @param bool            $with_branch Include branchID.
	 * @return array
	 */
	public static function address( $settings, $with_branch = false ) {
		$address = array(
			'country'               => $settings->get( 'country', 'EG' ),
			'governate'             => (string) $settings->get( 'governate' ),
			'regionCity'            => (string) $settings->get( 'region_city' ),
			'street'                => (string) $settings->get( 'street' ),
			'buildingNumber'        => (string) $settings->get( 'building_number' ),
		);
		if ( '' !== $settings->get( 'postal_code' ) ) {
			$address['postalCode'] = (string) $settings->get( 'postal_code' );
		}
		if ( '' !== $settings->get( 'floor' ) ) {
			$address['floor'] = (string) $settings->get( 'floor' );
		}
		if ( '' !== $settings->get( 'room' ) ) {
			$address['room'] = (string) $settings->get( 'room' );
		}
		if ( '' !== $settings->get( 'landmark' ) ) {
			$address['landmark'] = (string) $settings->get( 'landmark' );
		}
		if ( '' !== $settings->get( 'extra_address' ) ) {
			$address['additionalInformation'] = (string) $settings->get( 'extra_address' );
		}
		if ( $with_branch ) {
			$address = array_merge( array( 'branchID' => (string) $settings->get( 'branch_id' ) ), $address );
		}
		return $address;
	}

	/**
	 * Receiver block for an invoice. Business buyers need a 9 digit RIN.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function receiver( $order ) {
		$rin    = preg_replace( '/\D/', '', (string) $order->get_meta( '_eta_ew_buyer_rin' ) );
		$is_b2b = ( 9 === strlen( $rin ) );

		$name = $order->get_billing_company();
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		$address = array(
			'country'    => $order->get_billing_country() ? $order->get_billing_country() : 'EG',
			'governate'  => $order->get_billing_state(),
			'regionCity' => $order->get_billing_city(),
			'street'     => $order->get_billing_address_1(),
			'buildingNumber' => $order->get_billing_address_2() ? $order->get_billing_address_2() : '0',
		);
		if ( $order->get_billing_postcode() ) {
			$address['postalCode'] = $order->get_billing_postcode();
		}

		return array(
			'address' => $address,
			'type'    => $is_b2b ? 'B' : 'P',
			'id'      => $is_b2b ? $rin : '',
			'name'    => ( '' === $name ) ? __( 'Walk-in customer', 'fattora-e-invoice-for-woocommerce' ) : $name,
		);
	}

	/**
	 * Buyer block for a receipt.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function receipt_buyer( $order ) {
		$rin  = preg_replace( '/\D/', '', (string) $order->get_meta( '_eta_ew_buyer_rin' ) );
		$name = $order->get_billing_company();
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		$buyer = array(
			'type' => ( 9 === strlen( $rin ) ) ? 'B' : 'P',
			'id'   => ( 9 === strlen( $rin ) ) ? $rin : '',
			'name' => ( '' === $name ) ? __( 'Walk-in customer', 'fattora-e-invoice-for-woocommerce' ) : $name,
		);
		$phone = $order->get_billing_phone();
		if ( '' !== $phone ) {
			$buyer['mobileNumber'] = $phone;
		}
		return $buyer;
	}

	/**
	 * Invoice lines from order items, shipping and fees.
	 *
	 * @param WC_Order        $order    Order.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	public static function order_lines( $order, $settings ) {
		$lines = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			$quantity   = (float) $item->get_quantity();
			$subtotal   = self::money( $item->get_subtotal() );
			$net        = self::money( $item->get_total() );
			$tax        = self::money( $item->get_total_tax() );
			$product    = $item->get_product();
			$item_code  = $product ? (string) $product->get_meta( '_eta_ew_item_code' ) : '';
			$unit_type  = $product ? (string) $product->get_meta( '_eta_ew_unit_type' ) : '';
			if ( '' === $item_code && $product ) {
				$item_code = (string) $product->get_sku();
			}

			$lines[] = self::line(
				array(
					'description'   => $item->get_name(),
					'internal_code' => (string) ( $product ? $product->get_id() : $item_id ),
					'item_code'     => $item_code,
					'unit_type'     => $unit_type,
					'quantity'      => $quantity,
					'gross'         => $subtotal,
					'net'           => $net,
					'tax'           => $tax,
				),
				$settings
			);
		}

		$shipping = self::money( $order->get_shipping_total() );
		$ship_tax = self::money( $order->get_shipping_tax() );
		if ( $shipping > 0 ) {
			$lines[] = self::line(
				array(
					'description'   => __( 'Shipping', 'fattora-e-invoice-for-woocommerce' ),
					'internal_code' => 'shipping',
					'item_code'     => '',
					'unit_type'     => '',
					'quantity'      => 1,
					'gross'         => $shipping,
					'net'           => $shipping,
					'tax'           => $ship_tax,
				),
				$settings
			);
		}

		foreach ( $order->get_fees() as $fee_id => $fee ) {
			$amount = self::money( $fee->get_total() );
			if ( 0.0 === $amount ) {
				continue;
			}
			$lines[] = self::line(
				array(
					'description'   => $fee->get_name(),
					'internal_code' => 'fee-' . $fee_id,
					'item_code'     => '',
					'unit_type'     => '',
					'quantity'      => 1,
					'gross'         => $amount,
					'net'           => $amount,
					'tax'           => self::money( $fee->get_total_tax() ),
				),
				$settings
			);
		}

		return $lines;
	}

	/**
	 * Receipt item data from order items.
	 *
	 * @param WC_Order        $order    Order.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	public static function receipt_lines( $order, $settings ) {
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$product = $item->get_product();
			$code    = $product ? (string) $product->get_meta( '_eta_ew_item_code' ) : '';
			if ( '' === $code && $product ) {
				$code = (string) $product->get_sku();
			}
			$lines[] = self::receipt_line(
				array(
					'description'   => $item->get_name(),
					'internal_code' => (string) ( $product ? $product->get_id() : $item_id ),
					'item_code'     => $code,
					'unit_type'     => $product ? (string) $product->get_meta( '_eta_ew_unit_type' ) : '',
					'quantity'      => (float) $item->get_quantity(),
					'gross'         => self::money( $item->get_subtotal() ),
					'net'           => self::money( $item->get_total() ),
					'tax'           => self::money( $item->get_total_tax() ),
				),
				$settings
			);
		}
		return $lines;
	}

	/**
	 * One receipt item, using the eReceipt item schema (netSale / totalSale).
	 *
	 * @param array           $data     Line data.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	private static function receipt_line( array $data, $settings ) {
		$quantity   = max( 0.00001, (float) $data['quantity'] );
		$gross      = (float) $data['gross'];
		$net        = (float) $data['net'];
		$discount   = self::money( $gross - $net );
		$unit_price = self::money( $gross / $quantity );
		$rate       = ( $net > 0 ) ? round( ( (float) $data['tax'] / $net ) * 100, 2 ) : 0.0;
		$unit_type  = '' !== $data['unit_type'] ? $data['unit_type'] : (string) $settings->get( 'unit_type' );

		$line = array(
			'internalCode' => mb_substr( (string) $data['internal_code'], 0, 30 ),
			'description'  => mb_substr( wp_strip_all_tags( (string) $data['description'] ), 0, 500 ),
			'itemType'     => (string) $settings->get( 'item_type' ),
			'itemCode'     => (string) $data['item_code'],
			'unitType'     => $unit_type,
			'quantity'     => self::num( $data['quantity'] ),
			'unitPrice'    => self::num( $unit_price ),
			'totalSale'    => self::num( $gross ),
			'netSale'      => self::num( $net ),
		);
		if ( $discount > 0 ) {
			$line['commercialDiscountData'] = array(
				array(
					'amount'      => self::num( $discount ),
					'description' => __( 'Order discount', 'fattora-e-invoice-for-woocommerce' ),
				),
			);
		}
		$line['taxableItems'] = array(
			array(
				'taxType' => (string) $settings->get( 'tax_type' ),
				'subType' => (string) $settings->get( 'tax_subtype' ),
				'amount'  => self::num( $data['tax'] ),
				'rate'    => self::num( $rate ),
			),
		);
		$line['total'] = self::num( $net + (float) $data['tax'] );

		return $line;
	}

	/**
	 * One document line.
	 *
	 * @param array           $data     Line data.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array
	 */
	private static function line( array $data, $settings ) {
		$quantity   = max( 0.00001, (float) $data['quantity'] );
		$gross      = (float) $data['gross'];
		$net        = (float) $data['net'];
		$discount   = self::money( $gross - $net );
		$unit_price = self::money( $gross / $quantity );
		$rate       = ( $net > 0 ) ? round( ( (float) $data['tax'] / $net ) * 100, 2 ) : 0.0;

		$unit_type = '' !== $data['unit_type'] ? $data['unit_type'] : (string) $settings->get( 'unit_type' );

		$taxable = array(
			'taxType' => (string) $settings->get( 'tax_type' ),
			'amount'  => self::num( $data['tax'] ),
			'subType' => (string) $settings->get( 'tax_subtype' ),
			'rate'    => self::num( $rate ),
		);

		return array(
			'description'    => mb_substr( wp_strip_all_tags( (string) $data['description'] ), 0, 500 ),
			'itemType'       => (string) $settings->get( 'item_type' ),
			'itemCode'       => (string) $data['item_code'],
			'unitType'       => $unit_type,
			'quantity'       => self::num( $data['quantity'] ),
			'internalCode'   => mb_substr( (string) $data['internal_code'], 0, 30 ),
			'salesTotal'     => self::num( $gross ),
			'discount'       => array(
				'amount' => self::num( $discount ),
				'rate'   => self::num( 0 ),
			),
			'netTotal'       => self::num( $net ),
			'totalTaxableFees' => self::num( 0 ),
			'itemsDiscount'  => self::num( 0 ),
			'valueDifference' => self::num( 0 ),
			'total'          => self::num( $net + (float) $data['tax'] ),
			'taxableItems'   => array( $taxable ),
			'unitPrice'      => self::num( $unit_price ),
		);
	}

	/**
	 * Sum line totals.
	 *
	 * @param array  $lines Lines.
	 * @param string $mode  invoice|receipt.
	 * @return array
	 */
	public static function line_totals( array $lines, $mode = 'invoice' ) {
		$sales    = 0.0;
		$discount = 0.0;
		$net      = 0.0;
		$total    = 0.0;
		$taxes    = array();

		$is_receipt = ( 'receipt' === $mode );
		foreach ( $lines as $line ) {
			if ( $is_receipt ) {
				$sales += self::raw( $line['totalSale'] );
				$net   += self::raw( $line['netSale'] );
				if ( isset( $line['commercialDiscountData'] ) ) {
					foreach ( $line['commercialDiscountData'] as $commercial ) {
						$discount += self::raw( $commercial['amount'] );
					}
				}
			} else {
				$sales    += self::raw( $line['salesTotal'] );
				$discount += self::raw( $line['discount']['amount'] );
				$net      += self::raw( $line['netTotal'] );
			}
			$total    += self::raw( $line['total'] );
			foreach ( $line['taxableItems'] as $taxable ) {
				$type = $taxable['taxType'];
				if ( ! isset( $taxes[ $type ] ) ) {
					$taxes[ $type ] = 0.0;
				}
				$taxes[ $type ] += self::raw( $taxable['amount'] );
			}
		}

		return array(
			'sales'    => self::money( $sales ),
			'discount' => self::money( $discount ),
			'net'      => self::money( $net ),
			'total'    => self::money( $total ),
			'taxes'    => $taxes,
		);
	}

	/**
	 * Read the numeric value back out of a wrapped number.
	 *
	 * @param mixed $value Value.
	 * @return float
	 */
	private static function raw( $value ) {
		if ( $value instanceof ETA_EW_Json_Number ) {
			return (float) $value->raw;
		}
		return (float) $value;
	}

	/**
	 * Tax totals block.
	 *
	 * @param array  $totals Totals.
	 * @param string $mode   invoice|receipt.
	 * @return array
	 */
	public static function tax_totals( array $totals, $mode = 'invoice' ) {
		$out = array();
		foreach ( $totals['taxes'] as $type => $amount ) {
			$row = array(
				'taxType' => $type,
				'amount'  => self::num( self::money( $amount ) ),
			);
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Order date in the format ETA expects.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function issued_at( $order ) {
		$created = $order->get_date_created();
		$time    = $created ? $created->getTimestamp() : time();
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * Internal document id.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function internal_id( $order ) {
		return mb_substr( 'WC-' . $order->get_order_number(), 0, 100 );
	}

	/**
	 * Payment method name used on receipts.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function payment_method( $order ) {
		$title = $order->get_payment_method_title();
		if ( '' === $title ) {
			$title = $order->get_payment_method();
		}
		$title = strtolower( (string) $title );
		if ( false !== strpos( $title, 'cash' ) || false !== strpos( $title, 'cod' ) || false !== strpos( $title, 'دفع' ) ) {
			return 'Cash';
		}
		return ( '' === $title ) ? 'Cash' : 'Card';
	}

	/**
	 * Previous receipt UUID for the device chain.
	 *
	 * @param ETA_EW_Settings $settings Settings.
	 * @return string
	 */
	public static function previous_uuid( $settings ) {
		$chain = get_option( 'eta_ew_receipt_chain', array() );
		$key   = (string) $settings->get( 'device_serial' );
		if ( '' === $key ) {
			$key = 'default';
		}
		return isset( $chain[ $key ] ) ? (string) $chain[ $key ] : '0';
	}

	/**
	 * Remember the last receipt UUID issued by a device.
	 *
	 * @param ETA_EW_Settings $settings Settings.
	 * @param string          $uuid     UUID.
	 * @return void
	 */
	public static function store_receipt_uuid( $settings, $uuid ) {
		$chain = get_option( 'eta_ew_receipt_chain', array() );
		$chain = is_array( $chain ) ? $chain : array();
		$key   = (string) $settings->get( 'device_serial' );
		if ( '' === $key ) {
			$key = 'default';
		}
		$chain[ $key ] = $uuid;
		update_option( 'eta_ew_receipt_chain', $chain, false );
	}

	/**
	 * Receipt UUID: SHA-256 of the canonical receipt with an empty uuid.
	 *
	 * @param array $doc Receipt document.
	 * @return string
	 */
	public static function receipt_uuid( array $doc ) {
		$doc['header']['uuid'] = '';
		$json                  = ETA_EW_Json::encode( $doc );
		return ETA_EW_Canonical::hash( $json );
	}

	/**
	 * Offline checks that mirror ETA's core field and calculation rules.
	 *
	 * @param array  $doc      Document.
	 * @param string $doc_type invoice|receipt.
	 * @param ETA_EW_Settings $settings Settings.
	 * @return array List of error messages.
	 */
	public static function validate( array $doc, $doc_type, $settings ) {
		$errors = array();
		$rin    = (string) $settings->get( 'rin' );

		if ( ! preg_match( '/^\d{9}$/', $rin ) ) {
			$errors[] = __( 'The seller tax registration number (RIN) must be exactly 9 digits.', 'fattora-e-invoice-for-woocommerce' );
		}
		if ( ! $settings->has_issuer_address() ) {
			$errors[] = __( 'The seller address is incomplete: governorate, city, street and building number are required.', 'fattora-e-invoice-for-woocommerce' );
		}

		if ( 'receipt' === $doc_type ) {
			$currency = isset( $doc['header']['currency'] ) ? strtoupper( (string) $doc['header']['currency'] ) : 'EGP';
			if ( 'EGP' !== $currency && 0.0 === self::raw( $doc['header']['exchangeRate'] ) ) {
				$errors[] = __( 'Receipts must be in EGP. Set the store currency to Egyptian pounds, or the exchange rate will be missing.', 'fattora-e-invoice-for-woocommerce' );
			}
		}

		if ( 'invoice' === $doc_type ) {
			if ( ! empty( $doc['receiver']['id'] ) && 'B' === $doc['receiver']['type'] && ! preg_match( '/^\d{9}$/', $doc['receiver']['id'] ) ) {
				$errors[] = __( 'A business buyer needs a 9 digit tax registration number.', 'fattora-e-invoice-for-woocommerce' );
			}
			$lines = $doc['invoiceLines'];
		} else {
			$lines = $doc['itemData'];
			if ( '' === (string) $settings->get( 'device_serial' ) ) {
				$errors[] = __( 'The POS device serial number is required for receipts. Register the device on pos.eta.gov.eg first.', 'fattora-e-invoice-for-woocommerce' );
			}
		}

		if ( empty( $lines ) ) {
			$errors[] = __( 'The order has no lines to invoice.', 'fattora-e-invoice-for-woocommerce' );
		}

		$is_receipt_doc = ( 'receipt' === $doc_type );

		foreach ( $lines as $index => $line ) {
			$number = $index + 1;
			if ( '' === (string) $line['itemCode'] ) {
				/* translators: %d: line number. */
				$errors[] = sprintf( __( 'Line %d has no ETA item code. Set the ETA item code on the product, or a SKU that is a valid EGS/GS1 code.', 'fattora-e-invoice-for-woocommerce' ), $number );
			}
			if ( $is_receipt_doc ) {
				$sales = self::raw( $line['totalSale'] );
				$net   = self::raw( $line['netSale'] );
				$disc  = 0.0;
				if ( isset( $line['commercialDiscountData'] ) ) {
					foreach ( $line['commercialDiscountData'] as $commercial ) {
						$disc += self::raw( $commercial['amount'] );
					}
				}
			} else {
				$sales = self::raw( $line['salesTotal'] );
				$net   = self::raw( $line['netTotal'] );
				$disc  = self::raw( $line['discount']['amount'] );
			}
			if ( abs( ( $sales - $disc ) - $net ) > 0.5 ) {
				/* translators: %d: line number. */
				$errors[] = sprintf( __( 'Line %d: net total does not equal sales total minus discount.', 'fattora-e-invoice-for-woocommerce' ), $number );
			}
			$tax_sum = 0.0;
			foreach ( $line['taxableItems'] as $taxable ) {
				$tax_sum += self::raw( $taxable['amount'] );
				if ( self::raw( $taxable['rate'] ) < 0 || self::raw( $taxable['rate'] ) > 999 ) {
					/* translators: %d: line number. */
					$errors[] = sprintf( __( 'Line %d: the tax rate must be between 0 and 999.', 'fattora-e-invoice-for-woocommerce' ), $number );
				}
			}
			if ( abs( ( $net + $tax_sum ) - self::raw( $line['total'] ) ) > 0.5 ) {
				/* translators: %d: line number. */
				$errors[] = sprintf( __( 'Line %d: line total does not equal net total plus tax.', 'fattora-e-invoice-for-woocommerce' ), $number );
			}
		}

		$issued = 'invoice' === $doc_type ? $doc['dateTimeIssued'] : $doc['header']['dateTimeIssued'];
		if ( strtotime( $issued ) > time() + 60 ) {
			$errors[] = __( 'The issue date cannot be in the future.', 'fattora-e-invoice-for-woocommerce' );
		}

		if ( 'invoice' === $doc_type && '1.0' === (string) $doc['documentTypeVersion'] && 'p12' !== $settings->get( 'sign_mode' ) ) {
			$errors[] = __( 'Invoice version 1.0 must be signed. Upload a certificate in the settings, or use version 0.9 (ETA does not check signatures on 0.9).', 'fattora-e-invoice-for-woocommerce' );
		}

		return $errors;
	}
}
