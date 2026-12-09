/**
 * Removes the mail guard written by global-setup.js.
 */
module.exports = async () => {
	require( './mail-guard' ).remove();
};
