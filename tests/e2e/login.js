/**
 * Log in without the form. WordPress moves the focus to the username 200 ms after its login page loads; typed text
 * could land in the wrong field, and the browser then refused to submit.
 *
 * @param {import('@playwright/test').Page} page     Page; its browser context gets the login cookies.
 * @param {string}                          user     Username (the wp-env admin).
 * @param {string}                          password Password.
 */
async function login( page, user = 'admin', password = 'password' ) {
	const response = await page.request.post( '/wp-login.php', {
		form: { log: user, pwd: password },
		maxRedirects: 0,
	} );
	if ( response.status() !== 302 ) {
		throw new Error( `Login failed with status ${ response.status() }.` );
	}
}

module.exports = { login };
