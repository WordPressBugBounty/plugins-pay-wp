<table>
	<tr>
		<td>
			<label><input type="radio" name="channel"
							value="<?php echo esc_attr( $channel['gatewayID'] ); ?>"> <img
						src="<?php echo esc_url( $channel['iconURL'] ); ?>"> <?php echo esc_html( $channel['gatewayName'] ); ?>
			</label>
		</td>
	</tr>
</table>