#!/usr/bin/env zsh

# This file is part of the Symfony package.
#
# (c) Fabien Potencier <fabien@symfony.com>
#
# For the full copyright and license information, please view
# https://symfony.com/doc/current/contributing/code/license.html

# Runs the zsh completion of a command line and prints one logical suggestion per line.
#
# The completion widget is called directly, with _describe stubbed to print the
# candidates instead of displaying them. This keeps the test deterministic while
# still running the real completion script.
#
# Usage: zsh.zsh <completion script> <command line> [<alias definition>]

emulate -L zsh
setopt no_nomatch

local completion_script="$1"
local command_line="$2"
local alias_definition="$3"
local separator=$'\1'
local backslash=$'\2'

local -a words
words=("${(z)command_line}")
if [[ "$command_line" == *' ' ]]; then
    words+=('')
fi
local CURRENT=$#words

# the word being completed, without the quotes typed by the user
local current_word="${words[CURRENT]}"
current_word="${current_word#[\'\"]}"

# _describe is called as: _describe "completions" <array name> [-P <prefix>]
# It hands the candidates over to compadd, which only keeps the ones matching
# the word being completed. The stub does the same filtering, and removes the
# backslashes that are not escaped as the real function does.
_describe() {
    local -a candidates
    candidates=("${(@P)2}")
    local prefix='' candidate
    if [[ "$3" == '-P' ]]; then
        prefix="$4"
    fi

    for candidate in $candidates; do
        # keep the value only, the description is separated by an unescaped colon
        candidate="${candidate//\\\\/$backslash}"
        candidate="${candidate//\\:/$separator}"
        candidate="${candidate%%:*}"
        candidate="${candidate//\\/}"
        candidate="${candidate//$separator/:}"
        candidate="${candidate//$backslash/\\}"

        if [[ "$candidate" == "${current_word#$prefix}"* ]]; then
            print -r -- "$candidate"
        fi
    done
}

# compset -P '*=' is called before _files and _directories to complete the value
# of an option. It keeps the "--option=" part out of the word being completed.
local ignored_prefix=''
compset() {
    if [[ "$1" == '-P' && "$current_word" == *=* ]]; then
        ignored_prefix="${current_word%%=*}="
    fi
}

# _files and _directories complete the paths starting with the word being
# completed and add a slash to the directories. When no directory matches, the
# real _directories falls back to the files unless the file-patterns style says
# otherwise. The stub does not.
_files() {
    local -a files=(${~${(b)current_word#$ignored_prefix}}*(NM)) matches
    local file
    while (( $# )); do
        for file in "$files[@]"; do
            [[ "$file" == */ || ${file:t} == ${~2} ]] && matches+=("$file")
        done
        shift 2
    done

    # By default _files falls back to all files when no pattern matches.
    if (( $#matches )); then
        print -rl -- "${(@u)matches}"
    else
        print -rl -- "$files[@]"
    fi
}
_directories() {
    print -rl -- ${~${(b)current_word#$ignored_prefix}}*(N-/M)
}

# the completion script is a compdef file, ignore the compdef call
compdef() { :; }

source "$completion_script"

# the function is named after the command the script was dumped for
local completion_function="$(grep -o '^_sf_[A-Za-z0-9_]*' $completion_script | head -n1)"

if [ -n "$alias_definition" ]; then
    alias "$alias_definition"
fi

"$completion_function"
