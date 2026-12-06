/*
 * The Dispatch Setup app's program (DSP-58). It only starts the setup script the app carries,
 * Contents/Resources/setup.sh (the Mac and Linux setup, filled in for the site by bin/build-installer mac), with
 * --dialog, so it asks in macOS dialogs and no Terminal window opens. It is a compiled program rather than a script
 * so the app can be signed with the hardened runtime and notarized like any other.
 */
#include <limits.h>
#include <mach-o/dyld.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

int main(void) {
	char exe[PATH_MAX], real[PATH_MAX], script[PATH_MAX];
	uint32_t size = sizeof exe;
	if (_NSGetExecutablePath(exe, &size) != 0 || realpath(exe, real) == NULL) {
		return 1;
	}
	/* .../Dispatch Setup.app/Contents/MacOS/dispatch-setup -> .../Contents/Resources/setup.sh */
	char *slash = strrchr(real, '/');
	if (slash == NULL) {
		return 1;
	}
	*slash = '\0';
	if (snprintf(script, sizeof script, "%s/../Resources/setup.sh", real) >= (int)sizeof script) {
		return 1;
	}
	execl("/bin/sh", "sh", script, "--dialog", (char *)NULL);
	return 1;
}
