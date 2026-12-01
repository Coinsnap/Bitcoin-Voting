(function ($) {
  // Wait until the DOM is fully loaded
  $(document).ready(function () {
    //  Voting poll setttings
    
    function toggleDonorFields() {
                    if ($('input[name="coinsnap_bitcoin_voting_polls_collect_donor_info"]').is(':checked')) {
                        $('#donor-info-fields').show();
                        $('#coinsnap_bitcoin_voting_polls_custom_field_name').prop('required', true);
                    } else {
                        $('#donor-info-fields').hide();
                        $('#coinsnap_bitcoin_voting_polls_custom_field_name').prop('required', false);
                    }
                }
    
    if($('input[name="coinsnap_bitcoin_voting_polls_collect_donor_info"]').length){
        $('input[name="coinsnap_bitcoin_voting_polls_collect_donor_info"]').change(toggleDonorFields);
        toggleDonorFields();
    }
    
    if($('#coinsnap_bitcoin_voting_polls_currency').length){
        
        setStep();
        $('#coinsnap_bitcoin_voting_polls_currency').change(
            function(){
                setStep();
            }    
        );
        
    }
    
    if($('.coinsnapConnectionStatus').length){
        
        
        let ajaxurl = coinsnap_bitcoin_voting_ajax.ajax_url;
        let data = {
            action: 'coinsnap_bitcoin_voting_connection_handler',
            apiNonce: coinsnap_bitcoin_voting_ajax.nonce,
            apiPost: coinsnap_bitcoin_voting_ajax.post
        };

        jQuery.post( ajaxurl, data, function( response ){

            connectionCheckResponse = $.parseJSON(response);
            let resultClass = (connectionCheckResponse.result === true)? 'success' : 'error';
            $('.coinsnapConnectionStatus').html('<span class="'+resultClass+'">'+ connectionCheckResponse.message +'</span>');
            
        });
    }
    
  });
  
    function setStep(){
        let step = 0.01;
        let currency = $('#coinsnap_bitcoin_voting_polls_currency').val();
        if(currency === 'RUB' || currency === 'JPY' || currency === 'SATS'){
            step = 1;
        }
        $('#coinsnap_bitcoin_voting_polls_amount').attr('step', step);
    }
  
})(jQuery);
