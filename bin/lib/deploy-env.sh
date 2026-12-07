# Sourced by bin/deploy and bin/server-files: reads the site's settings from deploy.env (or the file
# DISPATCH_DEPLOY_ENV names) into the environment. A variable already set in the environment wins over the file.
# The file holds only DISPATCH_*=value lines, blank lines and # comments; it is read, never run, and is gitignored,
# since it names the server. server/deploy.env.example lists every setting.
load_deploy_env() {
	local file="${DISPATCH_DEPLOY_ENV:-deploy.env}" line key val
	[ -f "$file" ] || return 0
	while IFS= read -r line || [ -n "$line" ]; do
		line="${line%$'\r'}"
		[[ "$line" =~ ^[[:space:]]*(#|$) ]] && continue
		if ! [[ "$line" =~ ^(DISPATCH_[A-Z0-9_]+)=(.*)$ ]]; then
			echo "$file: not a DISPATCH_NAME=value line: $line" >&2
			exit 2
		fi
		key="${BASH_REMATCH[1]}"
		val="${BASH_REMATCH[2]}"
		# One pair of quotes around the whole value is taken off; nothing inside is expanded.
		if [[ "$val" =~ ^\"(.*)\"$ ]] || [[ "$val" =~ ^\'(.*)\'$ ]]; then
			val="${BASH_REMATCH[1]}"
		fi
		[ -n "${!key+x}" ] || export "$key=$val"
	done < "$file"
}
