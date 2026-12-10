<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parse a Skroutz .xls attachment (binary BIFF8 OLE2, SpreadsheetML XML, or HTML table)
 * into an array of worksheets, each containing a 2D array of cell strings.
 *
 * @param string $raw_content Raw .xls bytes.
 * @return array<int, array<int, array<int, string>>>
 */
function skroutz_smart_cart_parse_xls_sheets( $raw_content ) {
	$raw_content = (string) $raw_content;
	if ( '' === $raw_content ) {
		return array();
	}

	// 1. Binary OLE2 Compound File (BIFF8 .xls).
	if ( "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" === substr( $raw_content, 0, 8 ) ) {
		return skroutz_smart_cart_parse_biff8_xls( $raw_content );
	}

	// 2. SpreadsheetML 2003 XML saved with .xls extension.
	if ( false !== stripos( $raw_content, '<Worksheet' ) && false !== stripos( $raw_content, '<Row' ) ) {
		$sheets = skroutz_smart_cart_parse_spreadsheetml_xls( $raw_content );
		if ( ! empty( $sheets ) ) {
			return $sheets;
		}
	}

	// 3. HTML table saved with .xls extension.
	if ( false !== stripos( $raw_content, '<table' ) && false !== stripos( $raw_content, '<tr' ) ) {
		$sheets = skroutz_smart_cart_parse_html_xls( $raw_content );
		if ( ! empty( $sheets ) ) {
			return $sheets;
		}
	}

	return array();
}

/**
 * Parse SpreadsheetML 2003 XML into worksheet 2D arrays.
 *
 * @param string $raw_content Raw XML string.
 * @return array<int, array<int, array<int, string>>>
 */
function skroutz_smart_cart_parse_spreadsheetml_xls( $raw_content ) {
	if ( ! function_exists( 'simplexml_load_string' ) ) {
		return array();
	}

	$prev_err = libxml_use_internal_errors( true );
	$doc      = simplexml_load_string( $raw_content );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev_err );

	if ( false === $doc ) {
		return array();
	}

	$worksheets = $doc->xpath( '//*[local-name()="Worksheet"]' );
	if ( ! is_array( $worksheets ) || empty( $worksheets ) ) {
		return array();
	}

	$sheets = array();
	foreach ( $worksheets as $ws ) {
		$row_nodes  = $ws->xpath( './/*[local-name()="Row"]' );
		$table_rows = array();
		if ( ! is_array( $row_nodes ) ) {
			continue;
		}

		foreach ( $row_nodes as $row_node ) {
			$cell_nodes = $row_node->xpath( './*[local-name()="Cell"]' );
			if ( ! is_array( $cell_nodes ) ) {
				continue;
			}

			$row_cells = array();
			$col_idx   = 0;
			$max_col   = -1;

			foreach ( $cell_nodes as $cell ) {
				$ss_attrs = $cell->attributes( 'urn:schemas-microsoft-com:office:spreadsheet' );
				if ( isset( $ss_attrs['Index'] ) ) {
					$col_idx = max( 0, (int) $ss_attrs['Index'] - 1 );
				} else {
					$plain_attrs = $cell->attributes();
					if ( isset( $plain_attrs['Index'] ) ) {
						$col_idx = max( 0, (int) $plain_attrs['Index'] - 1 );
					}
				}

				$data_nodes = $cell->xpath( './*[local-name()="Data"]' );
				$val        = ( is_array( $data_nodes ) && isset( $data_nodes[0] ) ) ? trim( (string) $data_nodes[0] ) : trim( (string) $cell );

				$row_cells[ $col_idx ] = $val;
				if ( $col_idx > $max_col ) {
					$max_col = $col_idx;
				}
				++$col_idx;
			}

			if ( $max_col >= 0 ) {
				$dense_row = array();
				for ( $c = 0; $c <= $max_col; $c++ ) {
					$dense_row[] = isset( $row_cells[ $c ] ) ? $row_cells[ $c ] : '';
				}
				$table_rows[] = $dense_row;
			}
		}

		if ( ! empty( $table_rows ) ) {
			$sheets[] = $table_rows;
		}
	}

	return $sheets;
}

/**
 * Parse an HTML table saved as .xls into a worksheet 2D array.
 *
 * @param string $raw_content Raw HTML string.
 * @return array<int, array<int, array<int, string>>>
 */
function skroutz_smart_cart_parse_html_xls( $raw_content ) {
	if ( ! class_exists( 'DOMDocument' ) ) {
		return array();
	}

	$html = $raw_content;
	if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $html, 'UTF-8' ) ) {
		$html = mb_convert_encoding( $html, 'UTF-8', 'Windows-1253' );
	}
	if ( false === stripos( $html, 'charset=' ) ) {
		$html = '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html;
	}

	$dom      = new DOMDocument();
	$prev_err = libxml_use_internal_errors( true );
	$loaded   = $dom->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev_err );

	if ( ! $loaded ) {
		return array();
	}

	$tables = $dom->getElementsByTagName( 'table' );
	$sheets = array();

	foreach ( $tables as $table ) {
		$table_rows = array();
		$tr_list    = $table->getElementsByTagName( 'tr' );
		foreach ( $tr_list as $tr ) {
			$row = array();
			foreach ( $tr->childNodes as $cell ) {
				if ( ! $cell instanceof DOMElement ) {
					continue;
				}
				$tag = strtolower( $cell->tagName );
				if ( 'td' !== $tag && 'th' !== $tag ) {
					continue;
				}
				$text    = preg_replace( '/\s+/u', ' ', trim( str_replace( "\xC2\xA0", ' ', $cell->textContent ) ) );
				$colspan = max( 1, (int) $cell->getAttribute( 'colspan' ) );
				$row[]   = (string) $text;
				for ( $k = 1; $k < $colspan; $k++ ) {
					$row[] = '';
				}
			}
			if ( ! empty( $row ) ) {
				$table_rows[] = $row;
			}
		}
		if ( ! empty( $table_rows ) ) {
			$sheets[] = $table_rows;
		}
	}

	return $sheets;
}

/**
 * Extract the Workbook (or Book) binary stream from an OLE2 Compound File.
 *
 * @param string $data Raw OLE2 file bytes.
 * @return string Empty string on failure.
 */
function skroutz_smart_cart_ole2_extract_workbook( $data ) {
	$total_len = strlen( $data );
	if ( $total_len < 512 ) {
		return '';
	}

	$sector_shift = unpack( 'v', substr( $data, 0x1E, 2 ) )[1];
	$mini_shift   = unpack( 'v', substr( $data, 0x20, 2 ) )[1];
	if ( $sector_shift < 7 || $sector_shift > 16 || $mini_shift < 3 || $mini_shift > $sector_shift ) {
		return '';
	}

	$sector_size      = 1 << $sector_shift;
	$mini_sector_size = 1 << $mini_shift;
	$dir_start        = unpack( 'V', substr( $data, 0x30, 4 ) )[1];
	$mini_cutoff      = unpack( 'V', substr( $data, 0x38, 4 ) )[1];
	$minifat_start    = unpack( 'V', substr( $data, 0x3C, 4 ) )[1];
	$difat_start      = unpack( 'V', substr( $data, 0x44, 4 ) )[1];
	$difat_count      = unpack( 'V', substr( $data, 0x48, 4 ) )[1];

	$end_of_chain = 0xFFFFFFFE;
	$free_sect    = 0xFFFFFFFF;
	$max_reg_sect = 0xFFFFFFFA;

	$read_sector = static function ( $sec_id ) use ( $data, $sector_size, $total_len ) {
		$offset = ( $sec_id + 1 ) * $sector_size;
		if ( $offset < 0 || $offset >= $total_len ) {
			return '';
		}
		return substr( $data, $offset, $sector_size );
	};

	// 1. Collect FAT sector IDs from header DIFAT (109 entries) + DIFAT chain.
	$fat_sector_ids = array();
	$inline_difat   = unpack( 'V109', substr( $data, 0x4C, 436 ) );
	foreach ( $inline_difat as $sec_id ) {
		if ( $sec_id <= $max_reg_sect ) {
			$fat_sector_ids[] = $sec_id;
		}
	}

	$curr_difat  = $difat_start;
	$difat_guard = 0;
	$per_difat   = (int) ( $sector_size / 4 ) - 1;
	while ( $curr_difat <= $max_reg_sect && $difat_guard < $difat_count + 16 ) {
		++$difat_guard;
		$sec_bytes = $read_sector( $curr_difat );
		if ( strlen( $sec_bytes ) < $sector_size ) {
			break;
		}
		$entries = array_values( unpack( 'V' . ( $per_difat + 1 ), $sec_bytes ) );
		for ( $i = 0; $i < $per_difat; $i++ ) {
			if ( $entries[ $i ] <= $max_reg_sect ) {
				$fat_sector_ids[] = $entries[ $i ];
			}
		}
		$curr_difat = $entries[ $per_difat ];
	}

	// 2. Build the FAT table.
	$fat            = array();
	$ints_per_sec   = (int) ( $sector_size / 4 );
	foreach ( $fat_sector_ids as $fat_sec_id ) {
		$sec_bytes = $read_sector( $fat_sec_id );
		if ( strlen( $sec_bytes ) < 4 ) {
			continue;
		}
		$count = (int) floor( strlen( $sec_bytes ) / 4 );
		$vals  = unpack( 'V' . $count, $sec_bytes );
		foreach ( $vals as $v ) {
			$fat[] = $v;
		}
	}

	if ( empty( $fat ) ) {
		return '';
	}

	$read_chain = static function ( $start_sec, $max_len = null ) use ( &$fat, $read_sector, $max_reg_sect, $end_of_chain, $free_sect ) {
		$out     = '';
		$curr    = $start_sec;
		$visited = 0;
		$limit   = count( $fat ) + 1;
		while ( $curr <= $max_reg_sect && $curr !== $end_of_chain && $curr !== $free_sect && $visited < $limit ) {
			++$visited;
			$out .= $read_sector( $curr );
			if ( null !== $max_len && strlen( $out ) >= $max_len ) {
				return substr( $out, 0, $max_len );
			}
			$curr = isset( $fat[ $curr ] ) ? $fat[ $curr ] : $end_of_chain;
		}
		return null !== $max_len ? substr( $out, 0, $max_len ) : $out;
	};

	// 3. Read directory entries to locate Root Entry and Workbook/Book stream.
	$dir_bytes = $read_chain( $dir_start );
	$dir_len   = strlen( $dir_bytes );
	if ( $dir_len < 128 ) {
		return '';
	}

	$root_start = $end_of_chain;
	$root_size  = 0;
	$wb_start   = null;
	$wb_size    = 0;
	$book_start = null;
	$book_size  = 0;

	for ( $pos = 0; $pos + 128 <= $dir_len; $pos += 128 ) {
		$entry      = substr( $dir_bytes, $pos, 128 );
		$entry_type = ord( $entry[0x42] );
		if ( 0 === $entry_type ) {
			continue;
		}

		$name_len = unpack( 'v', substr( $entry, 0x40, 2 ) )[1];
		$raw_name = substr( $entry, 0, max( 0, min( 64, $name_len - 2 ) ) );
		$name     = function_exists( 'mb_convert_encoding' )
			? strtolower( trim( mb_convert_encoding( $raw_name, 'UTF-8', 'UTF-16LE' ) ) )
			: strtolower( str_replace( "\x00", '', $raw_name ) );

		$start_sec = unpack( 'V', substr( $entry, 0x74, 4 ) )[1];
		$size      = unpack( 'V', substr( $entry, 0x78, 4 ) )[1];

		if ( 5 === $entry_type ) {
			$root_start = $start_sec;
			$root_size  = $size;
		} elseif ( 2 === $entry_type ) {
			if ( 'workbook' === $name ) {
				$wb_start = $start_sec;
				$wb_size  = $size;
			} elseif ( 'book' === $name ) {
				$book_start = $start_sec;
				$book_size  = $size;
			}
		}
	}

	if ( null === $wb_start && null !== $book_start ) {
		$wb_start = $book_start;
		$wb_size  = $book_size;
	}

	if ( null === $wb_start || $wb_size <= 0 ) {
		return '';
	}

	if ( $wb_size >= $mini_cutoff ) {
		return $read_chain( $wb_start, $wb_size );
	}

	// 4. Stream is stored inside the MiniStream (under cutoff).
	$mini_stream  = $read_chain( $root_start, $root_size );
	$minifat_raw  = $read_chain( $minifat_start );
	$minifat_cnt  = (int) floor( strlen( $minifat_raw ) / 4 );
	if ( '' === $mini_stream || $minifat_cnt <= 0 ) {
		return '';
	}

	$minifat = array_values( unpack( 'V' . $minifat_cnt, $minifat_raw ) );
	$out     = '';
	$curr    = $wb_start;
	$visited = 0;
	$limit   = count( $minifat ) + 1;
	while ( $curr <= $max_reg_sect && $curr !== $end_of_chain && $curr !== $free_sect && $visited < $limit ) {
		++$visited;
		$off = $curr * $mini_sector_size;
		if ( $off < strlen( $mini_stream ) ) {
			$out .= substr( $mini_stream, $off, $mini_sector_size );
		}
		if ( strlen( $out ) >= $wb_size ) {
			break;
		}
		$curr = isset( $minifat[ $curr ] ) ? $minifat[ $curr ] : $end_of_chain;
	}

	return substr( $out, 0, $wb_size );
}

/**
 * Decode a BIFF8 RK 32-bit packed number into a float/int value.
 *
 * @param int $rk Unsigned 32-bit RK integer.
 * @return float
 */
function skroutz_smart_cart_biff8_decode_rk( $rk ) {
	$div100 = ( 0 !== ( $rk & 0x01 ) );
	$is_int = ( 0 !== ( $rk & 0x02 ) );

	if ( $is_int ) {
		if ( 0 !== ( $rk & 0x80000000 ) ) {
			$val = -( ( ( ~$rk & 0xFFFFFFFF ) >> 2 ) + 1 );
		} else {
			$val = ( $rk >> 2 );
		}
		$num = (float) $val;
	} else {
		$packed = "\x00\x00\x00\x00" . pack( 'V', $rk & 0xFFFFFFFC );
		$num    = (float) unpack( 'e', $packed )[1];
	}

	return $div100 ? ( $num / 100.0 ) : $num;
}

/**
 * Decode a single inline BIFF8 string (used in LABEL, RSTRING, STRING records).
 *
 * @param string $buf Binary buffer starting at cch (uint16 LE).
 * @return string UTF-8 string.
 */
function skroutz_smart_cart_biff8_decode_inline_string( $buf ) {
	if ( strlen( $buf ) < 3 ) {
		return '';
	}

	$cch    = unpack( 'v', substr( $buf, 0, 2 ) )[1];
	$flags  = ord( $buf[2] );
	$offset = 3;

	$is_16bit = ( 0 !== ( $flags & 0x01 ) );
	$has_ext  = ( 0 !== ( $flags & 0x04 ) );
	$has_rich = ( 0 !== ( $flags & 0x08 ) );

	if ( $has_rich ) {
		$offset += 2;
	}
	if ( $has_ext ) {
		$offset += 4;
	}

	if ( 0 === $cch ) {
		return '';
	}

	$byte_len = $is_16bit ? ( $cch * 2 ) : $cch;
	$str_raw  = substr( $buf, $offset, $byte_len );

	if ( $is_16bit ) {
		return function_exists( 'mb_convert_encoding' )
			? mb_convert_encoding( $str_raw, 'UTF-8', 'UTF-16LE' )
			: str_replace( "\x00", '', $str_raw );
	}

	return function_exists( 'mb_convert_encoding' )
		? mb_convert_encoding( $str_raw, 'UTF-8', 'Windows-1252' )
		: $str_raw;
}

/**
 * Parse a BIFF8 Shared String Table (SST + any immediately following CONTINUE chunks).
 *
 * @param array<int, string> $chunks Array of raw record payloads starting with SST (minus its 8-byte header).
 * @param int                $unique_count Number of unique strings in the SST.
 * @return array<int, string>
 */
function skroutz_smart_cart_biff8_parse_sst( $chunks, $unique_count ) {
	$strings    = array();
	$chunk_idx  = 0;
	$pos        = 0;
	$num_chunks = count( $chunks );

	$ensure_chunk = static function () use ( &$chunks, &$chunk_idx, &$pos, $num_chunks ) {
		while ( $chunk_idx < $num_chunks && $pos >= strlen( $chunks[ $chunk_idx ] ) ) {
			++$chunk_idx;
			$pos = 0;
		}
		return $chunk_idx < $num_chunks;
	};

	$read_bytes = static function ( $n ) use ( &$chunks, &$chunk_idx, &$pos, $ensure_chunk ) {
		$out = '';
		while ( strlen( $out ) < $n ) {
			if ( ! $ensure_chunk() ) {
				break;
			}
			$avail = strlen( $chunks[ $chunk_idx ] ) - $pos;
			$take  = min( $n - strlen( $out ), $avail );
			$out  .= substr( $chunks[ $chunk_idx ], $pos, $take );
			$pos  += $take;
		}
		return $out;
	};

	$skip_bytes = static function ( $n ) use ( $read_bytes ) {
		if ( $n > 0 ) {
			$read_bytes( $n );
		}
	};

	for ( $i = 0; $i < $unique_count; $i++ ) {
		if ( ! $ensure_chunk() ) {
			break;
		}

		$hdr = $read_bytes( 3 );
		if ( strlen( $hdr ) < 3 ) {
			break;
		}

		$cch      = unpack( 'v', substr( $hdr, 0, 2 ) )[1];
		$flags    = ord( $hdr[2] );
		$is_16bit = ( 0 !== ( $flags & 0x01 ) );
		$has_ext  = ( 0 !== ( $flags & 0x04 ) );
		$has_rich = ( 0 !== ( $flags & 0x08 ) );

		$runs = 0;
		if ( $has_rich ) {
			$runs_raw = $read_bytes( 2 );
			$runs     = ( 2 === strlen( $runs_raw ) ) ? unpack( 'v', $runs_raw )[1] : 0;
		}

		$ext_len = 0;
		if ( $has_ext ) {
			$ext_raw = $read_bytes( 4 );
			$ext_len = ( 4 === strlen( $ext_raw ) ) ? unpack( 'V', $ext_raw )[1] : 0;
		}

		$chars_left = $cch;
		$str_utf8   = '';

		while ( $chars_left > 0 ) {
			if ( ! $ensure_chunk() ) {
				break;
			}

			// When a string continues into a new CONTINUE chunk, the first byte is a compression flag.
			if ( 0 === $pos && $chunk_idx > 0 ) {
				$cont_flag = ord( $chunks[ $chunk_idx ][0] );
				$pos       = 1;
				$is_16bit  = ( 0 !== ( $cont_flag & 0x01 ) );
			}

			$avail_bytes = strlen( $chunks[ $chunk_idx ] ) - $pos;
			if ( $avail_bytes <= 0 ) {
				continue;
			}

			$char_size   = $is_16bit ? 2 : 1;
			$avail_chars = (int) floor( $avail_bytes / $char_size );
			if ( $avail_chars <= 0 ) {
				++$chunk_idx;
				$pos = 0;
				continue;
			}

			$take_chars = min( $chars_left, $avail_chars );
			$take_bytes = $take_chars * $char_size;
			$raw_slice  = substr( $chunks[ $chunk_idx ], $pos, $take_bytes );
			$pos       += $take_bytes;
			$chars_left -= $take_chars;

			if ( $is_16bit ) {
				$str_utf8 .= function_exists( 'mb_convert_encoding' )
					? mb_convert_encoding( $raw_slice, 'UTF-8', 'UTF-16LE' )
					: str_replace( "\x00", '', $raw_slice );
			} else {
				$str_utf8 .= function_exists( 'mb_convert_encoding' )
					? mb_convert_encoding( $raw_slice, 'UTF-8', 'Windows-1252' )
					: $raw_slice;
			}
		}

		if ( $runs > 0 ) {
			$skip_bytes( $runs * 4 );
		}
		if ( $ext_len > 0 ) {
			$skip_bytes( $ext_len );
		}

		$strings[] = $str_utf8;
	}

	return $strings;
}

/**
 * Format a numeric Excel cell value cleanly as string.
 *
 * @param float $num Numeric cell value.
 * @return string
 */
function skroutz_smart_cart_format_xls_number( $num ) {
	if ( abs( $num - round( $num ) ) < 1e-9 ) {
		return (string) (int) round( $num );
	}
	return rtrim( rtrim( sprintf( '%.6F', $num ), '0' ), '.' );
}

/**
 * Parse a binary BIFF8 (.xls) stream into worksheet 2D arrays.
 *
 * @param string $raw_content Raw binary .xls file bytes.
 * @return array<int, array<int, array<int, string>>>
 */
function skroutz_smart_cart_parse_biff8_xls( $raw_content ) {
	$wb = skroutz_smart_cart_ole2_extract_workbook( $raw_content );
	$len = strlen( $wb );
	if ( $len < 8 ) {
		return array();
	}

	// Pass 1: Read globals (BOUNDSHEET offsets + SST).
	$sst           = array();
	$sheet_offsets = array();
	$pos           = 0;

	while ( $pos + 4 <= $len ) {
		$rec_id  = unpack( 'v', substr( $wb, $pos, 2 ) )[1];
		$rec_len = unpack( 'v', substr( $wb, $pos + 2, 2 ) )[1];
		$payload = substr( $wb, $pos + 4, $rec_len );
		$pos    += 4 + $rec_len;

		if ( 0x0085 === $rec_id && strlen( $payload ) >= 8 ) {
			// BOUNDSHEET
			$sheet_offsets[] = unpack( 'V', substr( $payload, 0, 4 ) )[1];
		} elseif ( 0x00FC === $rec_id && strlen( $payload ) >= 8 ) {
			// SST followed by any CONTINUE (0x003C) records.
			$unique_cnt = unpack( 'V', substr( $payload, 4, 4 ) )[1];
			$chunks     = array( substr( $payload, 8 ) );

			while ( $pos + 4 <= $len ) {
				$next_id  = unpack( 'v', substr( $wb, $pos, 2 ) )[1];
				$next_len = unpack( 'v', substr( $wb, $pos + 2, 2 ) )[1];
				if ( 0x003C !== $next_id ) {
					break;
				}
				$chunks[] = substr( $wb, $pos + 4, $next_len );
				$pos     += 4 + $next_len;
			}

			$sst = skroutz_smart_cart_biff8_parse_sst( $chunks, $unique_cnt );
		} elseif ( 0x000A === $rec_id ) {
			// End of Globals substream.
			break;
		}
	}

	// Fallback if no BOUNDSHEET records were present: scan for worksheet BOF records.
	if ( empty( $sheet_offsets ) ) {
		$scan = $pos;
		while ( $scan + 4 <= $len ) {
			$rec_id  = unpack( 'v', substr( $wb, $scan, 2 ) )[1];
			$rec_len = unpack( 'v', substr( $wb, $scan + 2, 2 ) )[1];
			if ( 0x0809 === $rec_id && $rec_len >= 4 ) {
				$dt = unpack( 'v', substr( $wb, $scan + 6, 2 ) )[1];
				if ( 0x0010 === $dt ) {
					$sheet_offsets[] = $scan;
				}
			}
			$scan += 4 + $rec_len;
		}
	}

	$sheets = array();

	// Pass 2: Parse each worksheet substream.
	foreach ( $sheet_offsets as $offset ) {
		if ( $offset < 0 || $offset + 4 > $len ) {
			continue;
		}

		$cells              = array();
		$last_formula_cell  = null;
		$spos               = $offset;

		while ( $spos + 4 <= $len ) {
			$rec_id  = unpack( 'v', substr( $wb, $spos, 2 ) )[1];
			$rec_len = unpack( 'v', substr( $wb, $spos + 2, 2 ) )[1];
			$payload = substr( $wb, $spos + 4, $rec_len );
			$spos   += 4 + $rec_len;

			if ( 0x000A === $rec_id ) {
				// EOF
				break;
			}

			switch ( $rec_id ) {
				case 0x00FD: // LABELSST
					if ( strlen( $payload ) >= 10 ) {
						$r    = unpack( 'v', substr( $payload, 0, 2 ) )[1];
						$c    = unpack( 'v', substr( $payload, 2, 2 ) )[1];
						$isst = unpack( 'V', substr( $payload, 6, 4 ) )[1];
						$cells[ $r ][ $c ] = isset( $sst[ $isst ] ) ? $sst[ $isst ] : '';
					}
					$last_formula_cell = null;
					break;

				case 0x0204: // LABEL
				case 0x00D6: // RSTRING
					if ( strlen( $payload ) >= 9 ) {
						$r = unpack( 'v', substr( $payload, 0, 2 ) )[1];
						$c = unpack( 'v', substr( $payload, 2, 2 ) )[1];
						$cells[ $r ][ $c ] = skroutz_smart_cart_biff8_decode_inline_string( substr( $payload, 6 ) );
					}
					$last_formula_cell = null;
					break;

				case 0x0203: // NUMBER
					if ( strlen( $payload ) >= 14 ) {
						$r   = unpack( 'v', substr( $payload, 0, 2 ) )[1];
						$c   = unpack( 'v', substr( $payload, 2, 2 ) )[1];
						$num = unpack( 'e', substr( $payload, 6, 8 ) )[1];
						$cells[ $r ][ $c ] = skroutz_smart_cart_format_xls_number( (float) $num );
					}
					$last_formula_cell = null;
					break;

				case 0x027E: // RK
					if ( strlen( $payload ) >= 10 ) {
						$r  = unpack( 'v', substr( $payload, 0, 2 ) )[1];
						$c  = unpack( 'v', substr( $payload, 2, 2 ) )[1];
						$rk = unpack( 'V', substr( $payload, 6, 4 ) )[1];
						$cells[ $r ][ $c ] = skroutz_smart_cart_format_xls_number( skroutz_smart_cart_biff8_decode_rk( $rk ) );
					}
					$last_formula_cell = null;
					break;

				case 0x00BD: // MULRK
					if ( strlen( $payload ) >= 10 ) {
						$r         = unpack( 'v', substr( $payload, 0, 2 ) )[1];
						$col_first = unpack( 'v', substr( $payload, 2, 2 ) )[1];
						$rk_count  = (int) floor( ( strlen( $payload ) - 6 ) / 6 );
						for ( $k = 0; $k < $rk_count; $k++ ) {
							$rk = unpack( 'V', substr( $payload, 4 + ( $k * 6 ) + 2, 4 ) )[1];
							$cells[ $r ][ $col_first + $k ] = skroutz_smart_cart_format_xls_number( skroutz_smart_cart_biff8_decode_rk( $rk ) );
						}
					}
					$last_formula_cell = null;
					break;

				case 0x0006: // FORMULA
					$last_formula_cell = null;
					if ( strlen( $payload ) >= 14 ) {
						$r      = unpack( 'v', substr( $payload, 0, 2 ) )[1];
						$c      = unpack( 'v', substr( $payload, 2, 2 ) )[1];
						$result = substr( $payload, 6, 8 );
						if ( "\xFF\xFF" !== substr( $result, 6, 2 ) ) {
							$num               = unpack( 'e', $result )[1];
							$cells[ $r ][ $c ] = skroutz_smart_cart_format_xls_number( (float) $num );
						} elseif ( 0 === ord( $result[0] ) ) {
							// Cached string value follows in STRING (0x0207) record.
							$last_formula_cell = array( $r, $c );
						}
					}
					break;

				case 0x0207: // STRING (for FORMULA)
					if ( is_array( $last_formula_cell ) ) {
						list( $fr, $fc ) = $last_formula_cell;
						$cells[ $fr ][ $fc ] = skroutz_smart_cart_biff8_decode_inline_string( $payload );
					}
					$last_formula_cell = null;
					break;

				default:
					$last_formula_cell = null;
					break;
			}
		}

		if ( empty( $cells ) ) {
			continue;
		}

		ksort( $cells );
		$table_rows = array();
		foreach ( $cells as $row_cells ) {
			$max_col = max( array_keys( $row_cells ) );
			$dense   = array();
			for ( $c = 0; $c <= $max_col; $c++ ) {
				$dense[] = isset( $row_cells[ $c ] ) ? $row_cells[ $c ] : '';
			}
			$table_rows[] = $dense;
		}

		if ( ! empty( $table_rows ) ) {
			$sheets[] = $table_rows;
		}
	}

	return $sheets;
}
