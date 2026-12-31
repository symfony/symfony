#compdef {{ COMMAND_NAME }}

# This file is part of the Symfony package.
#
# (c) Fabien Potencier <fabien@symfony.com>
#
# For the full copyright and license information, please view
# https://symfony.com/doc/current/contributing/code/license.html

#
# zsh completions for {{ COMMAND_NAME }}
#
# References:
#   - https://github.com/spf13/cobra/blob/master/zsh_completions.go
#   - https://github.com/symfony/symfony/blob/5.4/src/Symfony/Component/Console/Resources/completion.bash
#
_sf_{{ COMMAND_NAME }}() {
    local lastParam out comp sf_cmd
    local -a completions flagPrefix requestComp inputs files

    # The user could have moved the cursor backwards on the command-line.
    # We need to trigger completion from the $CURRENT location, so we need
    # to truncate the command-line ($words) up to the $CURRENT location.
    # (We cannot use $CURSOR as its value does not work when a command is an alias.)
    words=("${(@)words[1,CURRENT]}") lastParam=${words[-1]}

    # For zsh, when completing a flag with an = (e.g., {{ COMMAND_NAME }} -n=<TAB>)
    # completions must be prefixed with the flag
    setopt local_options BASH_REMATCH
    if [[ "${lastParam}" =~ '-.*=' ]]; then
        # We are dealing with a flag with an =
        flagPrefix=(-P "${BASH_REMATCH}")
    fi

    # Prepare the command to obtain completions. An alias is resolved here,
    # because the request is no longer read again by the shell.
    sf_cmd="${words[1]}"
    if [[ -n "${aliases[$sf_cmd]}" ]]; then
        requestComp=(${(z)aliases[$sf_cmd]})
    else
        requestComp=(${~sf_cmd})
    fi

    requestComp+=(_complete --no-interaction -szsh -a{{ VERSION }} "-c$((CURRENT-1))")

    local w quote
    for w in "${words[@]}"; do
        # remove the quoting of typed values, the last one may miss its closing quote
        quote="${w[1]}"
        if [[ "$quote" = [\'\"] && "${(Q)w}" = "$w" ]]; then
            w+="$quote"
        fi
        w="${(Q)w}"
        # empty values are ignored
        if [ ! -z "$w" ]; then
            inputs+=("-i$w")
        fi
    done

    # Ensure at least 1 input
    if (( ! $#inputs )); then
        inputs=(-i' ')
    fi

    # The request is run without being read again by the shell, so that a
    # "$(...)" or a backtick typed on the command line is not executed
    out=$(SHELL_VERBOSITY=0 "${requestComp[@]}" "${inputs[@]}" 2>/dev/null)

    # The first line can ask to complete the paths or the directories along with the values
    case "${out%%$'\n'*}" in
        :paths)
            files=(_files)
            out="${out#:paths}"
            ;;
        :directories)
            files=(_directories)
            out="${out#:directories}"
            ;;
        :files:*)
            local header="${out%%$'\n'*}" extension
            files=(_files)
            for extension in "${(@s:|:)${header#:files:}}"; do
                files+=(-g "*.${(b)extension}")
            done
            out="${out#"$header"}"
            ;;
    esac

    while IFS='\n' read -r comp; do
        if [ -n "$comp" ]; then
            # If requested, completions are returned with a description.
            # The description is preceded by a TAB character.
            # For zsh's _describe, we need to use a : instead of a TAB.
            # We first need to escape any \ and : as part of the completion itself.
            comp=${comp//\\/\\\\}
            comp=${comp//:/\\:}
            local tab=$(printf '\t')
            comp=${comp//$tab/:}
            completions+=${comp}
        fi
    done < <(printf "%s\n" "${out[@]}")

    # Let inbuilt _describe handle completions
    _describe "completions" completions "${flagPrefix[@]}"
    local ret=$?

    # Let inbuilt _files or _directories complete the paths, after the "=" of an option
    if (( $#files )); then
        (( $#flagPrefix )) && compset -P '*='
        "${files[@]}" && ret=0
    fi

    return $ret
}

compdef _sf_{{ COMMAND_NAME }} {{ COMMAND_NAME }}
